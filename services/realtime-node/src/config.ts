function intEnv(name: string, fallback: number, min = 1, max = Number.MAX_SAFE_INTEGER): number {
  const raw = process.env[name];
  if (raw === undefined || raw === '') return fallback;
  const value = Number.parseInt(raw, 10);
  if (!Number.isFinite(value) || value < min || value > max) {
    throw new Error(`Env ${name} must be an integer in [${min}, ${max}], got "${raw}"`);
  }
  return value;
}

function listEnv(name: string): string[] {
  return (process.env[name] ?? '')
    .split(',')
    .map((s) => s.trim())
    .filter(Boolean);
}

export const config = {
  port: intEnv('PORT', 3002),
  host: process.env.HOST ?? '0.0.0.0',
  logLevel: process.env.LOG_LEVEL ?? 'info',
  redisUrl: process.env.REDIS_URL ?? 'redis://localhost:6379',
  rabbitmqUrl: process.env.RABBITMQ_URL ?? 'amqp://guest:guest@localhost:5672',

  /** Topic exchange booking-node / core-symfony publish to (routing key = event name). */
  eventsExchange: process.env.EVENTS_EXCHANGE ?? 'pulsetick.events',
  /** Shared queue of this service. Single-active-consumer: one instance consumes, the rest stand by. */
  queue: process.env.RABBITMQ_QUEUE ?? 'realtime.seat-status',
  /** Malformed messages are dead-lettered here instead of being requeued forever. */
  deadLetterExchange: process.env.RABBITMQ_DLX ?? 'pulsetick.events.dlx',
  /** How often the DLQ depth is polled for metrics / alerts. */
  dlqPollIntervalMs: intEnv('DLQ_POLL_INTERVAL_MS', 15_000, 1_000),
  /** Unacked messages in flight. Caps the batch buffer (and memory) during Redis outages. */
  prefetch: intEnv('RABBITMQ_PREFETCH', 2000),

  /** CLAUDE.md: buffer seat updates and emit every 50–100 ms. */
  batchIntervalMs: intEnv('BATCH_INTERVAL_MS', 100, 50, 100),
  /** Flush early when this many messages are buffered. */
  batchMaxSize: intEnv('BATCH_MAX_SIZE', 1000),
  /** How long processed eventIds are remembered for deduplication. */
  dedupTtlSec: intEnv('DEDUP_TTL_SEC', 86_400),

  /** nginx forwards /ws/* unchanged, so the Socket.io endpoint lives under /ws. */
  socketPath: process.env.SOCKET_PATH ?? '/ws/socket.io',
  /** Empty = same-origin only (traffic comes through nginx). */
  corsOrigins: listEnv('CORS_ORIGINS'),
  /** Subscribes of one concert within this window share one hall snapshot HGETALL. */
  snapshotCoalesceMs: intEnv('SNAPSHOT_COALESCE_MS', 20, 0, 1000),
  /** After SalesClosed the hall snapshot (hall:{concertId}) is kept this long, then expires. */
  hallTtlAfterCloseSec: intEnv('HALL_TTL_AFTER_CLOSE_SEC', 7 * 86_400),
  /** Snapshot read gives up after this; the subscribe is answered snapshot_unavailable. */
  snapshotTimeoutMs: intEnv('SNAPSHOT_TIMEOUT_MS', 2000, 100),
  /** RS256 public key of core-symfony (docs/api-contracts/auth.md §3). PEM text wins over the file. */
  jwtPublicKeyPem: process.env.JWT_PUBLIC_KEY_PEM || undefined,
  jwtPublicKeyFile: process.env.JWT_PUBLIC_KEY_FILE || undefined,
  /** How long to wait for core-symfony to create the key file on a cold start. */
  jwtKeyWaitMs: intEnv('JWT_KEY_WAIT_MS', 30_000),
  /** Max concert rooms a single socket may be subscribed to. */
  maxRoomsPerSocket: intEnv('MAX_ROOMS_PER_SOCKET', 5),
} as const;
