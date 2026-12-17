function intEnv(name: string, fallback: number): number {
  const raw = process.env[name];
  if (raw === undefined || raw === '') return fallback;
  const value = Number.parseInt(raw, 10);
  if (!Number.isFinite(value) || value <= 0) {
    throw new Error(`Env ${name} must be a positive integer, got "${raw}"`);
  }
  return value;
}

export const config = {
  port: intEnv('PORT', 3001),
  host: process.env.HOST ?? '0.0.0.0',
  logLevel: process.env.LOG_LEVEL ?? 'info',
  redisUrl: process.env.REDIS_URL ?? 'redis://localhost:6379',
  rabbitmqUrl: process.env.RABBITMQ_URL ?? 'amqp://guest:guest@localhost:5672',
  /** Topic exchange all domain events are published to (routing key = event name). */
  eventsExchange: process.env.EVENTS_EXCHANGE ?? 'pulsetick.events',
  /** Seat hold length in seconds (SeatReserved.expiresAt). MUST equal core-symfony SEAT_LOCK_TTL_SEC. */
  seatLockTtlSec: intEnv('SEAT_LOCK_TTL_SEC', 600),
  /**
   * Extra Redis lock TTL beyond the hold. core-symfony (PostgreSQL) ends holds and
   * announces it; the lock outlives the hold by this much so it never vanishes first.
   */
  holdGraceSec: intEnv('HOLD_GRACE_SEC', 120),
  /** Max seats one request may lock atomically. */
  maxSeatsPerReservation: intEnv('MAX_SEATS_PER_RESERVATION', 6),
  /** Waiting room: how long an admitted user may reserve seats. */
  queueAdmissionTtlSec: intEnv('QUEUE_ADMISSION_TTL_SEC', 600),
  /** Waiting room: max simultaneously admitted users per concert. */
  queueMaxActive: intEnv('QUEUE_MAX_ACTIVE', 500),
  /** Waiting room: max users admitted per tick per concert. */
  queueAdmitBatch: intEnv('QUEUE_ADMIT_BATCH', 100),
  /** Waiting room: admit tick period. */
  queueAdmitIntervalMs: intEnv('QUEUE_ADMIT_INTERVAL_MS', 1000),
  /** Waiting room: a waiter silent (no /queue-status poll) for this long loses their place. */
  queueHeartbeatTimeoutSec: intEnv('QUEUE_HEARTBEAT_TIMEOUT_SEC', 30),
  /** Max seats one user may hold per admission, across all /reserve calls. */
  maxSeatsPerAdmission: intEnv('MAX_SEATS_PER_ADMISSION', 6),
  /** RS256 public key of core-symfony (docs/api-contracts/auth.md §3). PEM text wins over the file. */
  jwtPublicKeyPem: process.env.JWT_PUBLIC_KEY_PEM || undefined,
  jwtPublicKeyFile: process.env.JWT_PUBLIC_KEY_FILE || undefined,
  /** How long to wait at startup for core-symfony to create the key file. */
  jwtKeyWaitMs: intEnv('JWT_KEY_WAIT_MS', 30_000),
  /** How long to wait for a broker confirm before failing the request. */
  publishConfirmTimeoutMs: intEnv('PUBLISH_CONFIRM_TIMEOUT_MS', 5000),
  /** Safety-net sweep period (holds core never ended, past expiry + grace). */
  expirySweepIntervalMs: intEnv('EXPIRY_SWEEP_INTERVAL_MS', 1000),
  /** Max holds claimed and announced per sweep batch. */
  expirySweepBatch: intEnv('EXPIRY_SWEEP_BATCH', 500),
  /** Queue of this service for core events: OrderPaid, SeatReleased, SalesOpened, SalesClosed (historic name). */
  orderPaidQueue: process.env.ORDER_PAID_QUEUE ?? 'booking.order-paid',
  /** Malformed messages are dead-lettered here (shared with realtime-node). */
  deadLetterExchange: process.env.RABBITMQ_DLX ?? 'pulsetick.events.dlx',
  /** Unacked OrderPaid deliveries in flight. */
  consumerPrefetch: intEnv('RABBITMQ_PREFETCH', 50),
  /** How long processed OrderPaid eventIds are remembered for deduplication. */
  dedupTtlSec: intEnv('DEDUP_TTL_SEC', 86_400),
} as const;
