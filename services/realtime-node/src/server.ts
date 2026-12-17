import { createServer } from 'node:http';
import { Redis } from 'ioredis';
import { SeatUpdateBatcher } from './batching/seatUpdateBatcher.js';
import { config } from './config.js';
import { AccessTokenVerifier, loadPublicKey } from './auth/jwt.js';
import { logger } from './logger.js';
import { metrics, registry } from './metrics.js';
import { ContractMonitor } from './rabbitmq/contractMonitor.js';
import { SeatEventConsumer } from './rabbitmq/consumer.js';
import { DlqWatcher } from './rabbitmq/dlqWatcher.js';
import { HallSnapshotReader } from './snapshot/hallSnapshot.js';
import { createSocketServer } from './sockets/server.js';

async function main(): Promise<void> {
  // pubClient: adapter PUBLISH + batcher dedup/barrier (must be the same connection).
  // maxRetriesPerRequest=null: commands wait for reconnect instead of rejecting — the adapter
  // fires PUBLISH without handling the promise, so a rejection would be unhandled.
  const pubClient = new Redis(config.redisUrl, { maxRetriesPerRequest: null });
  const subClient = pubClient.duplicate();
  // Snapshot reads: own connection (big HGETALL replies must not delay adapter PUBLISH /
  // barrier replies) and fail-fast, so a subscribe during a Redis outage gets an answer.
  const snapshotClient = new Redis(config.redisUrl, { enableOfflineQueue: false, maxRetriesPerRequest: 1 });
  snapshotClient.on('error', (err) => logger.error({ err }, 'Redis snapshot client error'));
  pubClient.on('error', (err) => logger.error({ err }, 'Redis pub client error'));
  subClient.on('error', (err) => logger.error({ err }, 'Redis sub client error'));

  // Never run without a key (auth.md §3): retry briefly on cold start, then fail fast.
  const jwtKey = await loadPublicKey(
    { pem: config.jwtPublicKeyPem, file: config.jwtPublicKeyFile },
    { waitMs: config.jwtKeyWaitMs, onRetry: () => logger.warn({}, 'JWT public key not available yet, retrying') },
  );

  // Before createSocketServer: the adapter PSUBSCRIBEs on subClient right away, and a
  // client still in its ready check (INFO) then fails it in subscriber mode.
  await Promise.all([waitReady(pubClient), waitReady(subClient), waitReady(snapshotClient)]);

  const http = createServer((req, res) => {
    if (req.method === 'GET' && (req.url === '/health' || req.url === '/ws/health')) {
      const redisOk = pubClient.status === 'ready' && subClient.status === 'ready' && snapshotClient.status === 'ready';
      const amqpOk = consumer.isReady;
      res.writeHead(redisOk && amqpOk ? 200 : 503, { 'content-type': 'application/json' });
      res.end(
        JSON.stringify({
          status: redisOk && amqpOk ? 'ok' : 'degraded',
          redis: redisOk,
          rabbitmq: amqpOk,
          contract: monitor.stats,
        }),
      );
      return;
    }
    // Internal only: nginx proxies /ws/* to this service, never /metrics.
    if (req.method === 'GET' && req.url === '/metrics') {
      metrics.sockets.set(io.engine.clientsCount);
      metrics.bufferSize.set(batcher.size);
      registry.metrics().then(
        (body) => {
          res.writeHead(200, { 'content-type': registry.contentType });
          res.end(body);
        },
        (err: unknown) => {
          logger.error({ err }, 'Failed to render metrics');
          res.writeHead(500).end();
        },
      );
      return;
    }
    res.writeHead(404).end();
  });

  const io = createSocketServer(http, {
    path: config.socketPath,
    corsOrigins: config.corsOrigins,
    maxRoomsPerSocket: config.maxRoomsPerSocket,
    pubClient,
    subClient,
    snapshots: new HallSnapshotReader({
      redis: snapshotClient,
      coalesceMs: config.snapshotCoalesceMs,
      timeoutMs: config.snapshotTimeoutMs,
    }),
    tokens: new AccessTokenVerifier(jwtKey),
    logger,
  });

  const batcher = new SeatUpdateBatcher({
    io,
    redis: pubClient,
    logger,
    intervalMs: config.batchIntervalMs,
    maxBatchSize: config.batchMaxSize,
    dedupTtlSec: config.dedupTtlSec,
    hallTtlAfterCloseSec: config.hallTtlAfterCloseSec,
  });

  const monitor = new ContractMonitor(logger);

  const consumer = new SeatEventConsumer({
    url: config.rabbitmqUrl,
    exchange: config.eventsExchange,
    queue: config.queue,
    deadLetterExchange: config.deadLetterExchange,
    prefetch: config.prefetch,
    batcher,
    monitor,
    logger,
  });

  const dlqWatcher = new DlqWatcher(consumer, logger, config.dlqPollIntervalMs);

  batcher.start();
  monitor.start();
  await consumer.start();
  dlqWatcher.start();
  await new Promise<void>((resolve) => http.listen(config.port, config.host, resolve));
  logger.info({ port: config.port, path: config.socketPath }, 'Realtime server listening');

  let shuttingDown = false;
  for (const signal of ['SIGINT', 'SIGTERM'] as const) {
    process.once(signal, () => {
      if (shuttingDown) return;
      shuttingDown = true;
      logger.info({ signal }, 'Shutting down');
      (async () => {
        dlqWatcher.stop();
        await consumer.stopConsuming(); // no new deliveries
        batcher.stop();
        await batcher.drain(2_000); // emit + ack what is buffered
        await consumer.close(); // anything left unacked is redelivered
        monitor.stop();
        await io.close();
        await Promise.allSettled([pubClient.quit(), subClient.quit(), snapshotClient.quit()]);
      })().then(
        () => process.exit(0),
        (err: unknown) => {
          logger.error({ err }, 'Error during shutdown');
          process.exit(1);
        },
      );
    });
  }
}

function waitReady(client: Redis): Promise<void> {
  if (client.status === 'ready') return Promise.resolve();
  return new Promise((resolve, reject) => {
    client.once('ready', () => resolve());
    client.once('end', () => reject(new Error('Redis connection ended before ready')));
  });
}

main().catch((err: unknown) => {
  logger.error({ err }, 'Failed to start realtime-node');
  process.exit(1);
});
