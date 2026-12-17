import Fastify from 'fastify';
import { Redis } from 'ioredis';
import { AccessTokenVerifier, loadPublicKey } from './auth/jwt.js';
import { requireAuth } from './auth/plugin.js';
import { config } from './config.js';
import { CoreEventsConsumer } from './rabbitmq/coreEventsConsumer.js';
import { EventPublisher } from './rabbitmq/publisher.js';
import { holdsRoutes } from './routes/holds.js';
import { queueRoutes } from './routes/queue.js';
import { reserveRoutes } from './routes/reserve.js';
import { SeatExpirySweeper } from './services/expirySweeper.js';
import { QueueManager } from './services/queueManager.js';
import { SeatLockService } from './services/redisLock.js';

async function main(): Promise<void> {
  const app = Fastify({
    logger: { level: config.logLevel },
    // nginx strips the /api/booking prefix and sits in front of us.
    trustProxy: true,
  });

  // Auth first: without the public key the service must not start (auth.md §3).
  const publicKey = await loadPublicKey(
    { pem: config.jwtPublicKeyPem, file: config.jwtPublicKeyFile },
    {
      waitMs: config.jwtKeyWaitMs,
      onRetry: (err) => app.log.warn({ err: (err as Error).message }, 'JWT public key not available yet, retrying'),
    },
  );
  const auth = requireAuth(new AccessTokenVerifier(publicKey));
  // Declared up front so every request object has the same shape (Fastify perf guidance).
  app.decorateRequest('userId', '');

  const redis = new Redis(config.redisUrl, {
    // Hot path: fail fast instead of queueing commands while Redis is down.
    enableOfflineQueue: false,
    maxRetriesPerRequest: 1,
  });
  redis.on('error', (err) => app.log.error({ err }, 'Redis error'));

  const publisher = new EventPublisher({
    url: config.rabbitmqUrl,
    exchange: config.eventsExchange,
    confirmTimeoutMs: config.publishConfirmTimeoutMs,
    logger: app.log,
  });

  const locks = new SeatLockService(redis, { ttlSec: config.seatLockTtlSec, graceSec: config.holdGraceSec });
  const queue = new QueueManager(
    redis,
    {
      admissionTtlSec: config.queueAdmissionTtlSec,
      maxActivePerConcert: config.queueMaxActive,
      admitBatchSize: config.queueAdmitBatch,
      admitIntervalMs: config.queueAdmitIntervalMs,
      heartbeatTimeoutSec: config.queueHeartbeatTimeoutSec,
      maxSeatsPerAdmission: config.maxSeatsPerAdmission,
    },
    (err) => app.log.error({ err }, 'Queue admit tick failed'),
  );

  // Safety net: announces holds core never ended (past expiry + grace) as SeatReleased "expired".
  const sweeper = new SeatExpirySweeper(
    locks,
    publisher,
    {
      intervalMs: config.expirySweepIntervalMs,
      batchSize: config.expirySweepBatch,
      maxBatchesPerTick: 10,
      graceMs: config.holdGraceSec * 1000,
    },
    app.log,
  );

  // core-symfony decisions: OrderPaid (sold), SeatReleased (drop lock), SalesOpened (pre-sold seats), SalesClosed (drop concert keys).
  const coreEvents = new CoreEventsConsumer({
    url: config.rabbitmqUrl,
    exchange: config.eventsExchange,
    queue: config.orderPaidQueue,
    deadLetterExchange: config.deadLetterExchange,
    prefetch: config.consumerPrefetch,
    dedupTtlSec: config.dedupTtlSec,
    seatLockTtlSec: config.seatLockTtlSec,
    locks,
    logger: app.log,
  });

  app.get('/health', async (_req, reply) => {
    const redisOk = redis.status === 'ready';
    const amqpOk = publisher.isReady;
    // The consumer is off the hot path: reported, but it does not fail the health check.
    return reply.code(redisOk && amqpOk ? 200 : 503).send({
      status: redisOk && amqpOk ? 'ok' : 'degraded',
      redis: redisOk,
      rabbitmq: amqpOk,
      coreEventsConsumer: coreEvents.isReady,
    });
  });

  await app.register(queueRoutes, { queue, auth });
  await app.register(holdsRoutes, { locks, auth });
  await app.register(reserveRoutes, { locks, publisher, queue, auth, maxSeats: config.maxSeatsPerReservation });

  app.addHook('onClose', async () => {
    queue.stop();
    // Let an in-flight sweep finish its publishes before the publisher closes.
    await Promise.all([sweeper.stop(), coreEvents.close()]);
    await publisher.close();
    await redis.quit().catch(() => redis.disconnect());
  });

  const redisReady =
    redis.status === 'ready'
      ? Promise.resolve()
      : new Promise<void>((resolve, reject) => {
          redis.once('ready', () => resolve());
          redis.once('end', () => reject(new Error('Redis connection ended before ready')));
        });
  // Don't accept traffic until both backends are up (compose waits on healthchecks too).
  await Promise.all([publisher.start(), redisReady]);

  queue.start();
  sweeper.start();
  coreEvents.start();
  await app.listen({ port: config.port, host: config.host });

  let shuttingDown = false;
  for (const signal of ['SIGINT', 'SIGTERM'] as const) {
    process.once(signal, () => {
      if (shuttingDown) return;
      shuttingDown = true;
      app.log.info({ signal }, 'Shutting down');
      app.close().then(
        () => process.exit(0),
        (err: unknown) => {
          app.log.error({ err }, 'Error during shutdown');
          process.exit(1);
        },
      );
    });
  }
}

main().catch((err: unknown) => {
  console.error('booking-node failed to start', err);
  process.exit(1);
});
