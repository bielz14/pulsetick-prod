// Redis Sorted Set waiting queue
import type { Redis } from 'ioredis';
import { closedKey } from './redisLock.js';

/**
 * Electronic waiting room.
 *
 * Keys per concert — the literal braces are a Redis Cluster hash tag, so every key
 * of one concert (including seat locks, see redisLock.ts) lives in one slot and
 * each Lua script below only touches keys of that slot:
 *   queue:{concertId}                  ZSET  member = userId, score = join time (ms)       -> FIFO line
 *   queue:{concertId}:seen             ZSET  member = userId, score = last heartbeat (ms)  -> waiters only
 *   queue:{concertId}:active           ZSET  member = userId, score = admission expiry (ms)
 *   queue:{concertId}:quota:{userId}   STRING seats taken during the current admission (expires with it)
 *   concert:{concertId}:closed         STRING set on SalesClosed: joining answers sales_closed
 *   queue:concerts                     SET   concerts that currently have someone waiting —
 *                                            another slot, so maintained OUTSIDE the scripts
 *
 * Flow: join -> ZADD NX into the line (position via ZRANK). Waiters keep their place
 * by polling /queue-status (heartbeat); those silent for longer than the heartbeat
 * timeout are dropped. A periodic admit tick moves the head of the line (ZRANGE +
 * ZREMRANGEBYRANK) into the active set while there is capacity. Only admitted users
 * may /reserve, and at most `maxSeatsPerAdmission` seats per admission.
 *
 * Every mutation is a Lua script, so several booking-node instances can run the
 * admit tick concurrently without over-admitting.
 */

export const CONCERTS_INDEX_KEY = 'queue:concerts';

export const queueKey = (concertId: string): string => `queue:{${concertId}}`;
export const seenKey = (concertId: string): string => `queue:{${concertId}}:seen`;
export const activeKey = (concertId: string): string => `queue:{${concertId}}:active`;
export const quotaKey = (concertId: string, userId: string): string => `queue:{${concertId}}:quota:${userId}`;

/** Max stale waiters dropped per tick per concert (bounds script run time). */
const STALE_EVICT_LIMIT = 1000;

/**
 * KEYS[1]=line, KEYS[2]=active, KEYS[3]=closed flag, KEYS[4]=seen
 * ARGV[1]=userId, ARGV[2]=now ms, ARGV[3]=admission ttl ms, ARGV[4]=max active
 * Returns {1, expiresAtMs} when admitted, {0, rank} when waiting, {2, 0} when sales are closed.
 * The caller adds the concert to the admit loop's work list (another slot).
 */
const JOIN_LUA = `
if redis.call('EXISTS', KEYS[3]) == 1 then
  return {2, 0}
end
local now = tonumber(ARGV[2])
local exp = redis.call('ZSCORE', KEYS[2], ARGV[1])
if exp and tonumber(exp) > now then
  return {1, exp}
end

local rank = redis.call('ZRANK', KEYS[1], ARGV[1])
if rank then
  redis.call('ZADD', KEYS[4], now, ARGV[1])
  return {0, rank}
end

-- Fast path: nobody waiting and free capacity -> admit right away, no tick delay.
redis.call('ZREMRANGEBYSCORE', KEYS[2], '-inf', now)
if redis.call('ZCARD', KEYS[1]) == 0 and redis.call('ZCARD', KEYS[2]) < tonumber(ARGV[4]) then
  local until_ms = now + tonumber(ARGV[3])
  redis.call('ZADD', KEYS[2], until_ms, ARGV[1])
  redis.call('PEXPIRE', KEYS[2], ARGV[3])
  return {1, tostring(until_ms)}
end

redis.call('ZADD', KEYS[1], 'NX', now, ARGV[1])
redis.call('ZADD', KEYS[4], now, ARGV[1])
return {0, redis.call('ZRANK', KEYS[1], ARGV[1])}
`;

/**
 * KEYS[1]=line, KEYS[2]=active, KEYS[3]=closed flag (unused, keeps the key list uniform), KEYS[4]=seen
 * ARGV[1]=now ms, ARGV[2]=admission ttl ms, ARGV[3]=max active, ARGV[4]=max batch,
 * ARGV[5]=concertId, ARGV[6]=heartbeat timeout ms, ARGV[7]=stale evict limit
 * Returns {admitted, evicted, still waiting}.
 */
const ADMIT_LUA = `
local now = tonumber(ARGV[1])

-- 1. Drop waiters that stopped polling (closed the tab): they must not burn slots.
local stale = redis.call('ZRANGEBYSCORE', KEYS[4], '-inf', now - tonumber(ARGV[6]), 'LIMIT', 0, tonumber(ARGV[7]))
if #stale > 0 then
  redis.call('ZREM', KEYS[1], unpack(stale))
  redis.call('ZREM', KEYS[4], unpack(stale))
end

-- 2. Free slots of lapsed admissions, then admit the head of the line.
redis.call('ZREMRANGEBYSCORE', KEYS[2], '-inf', now)
local free = tonumber(ARGV[3]) - redis.call('ZCARD', KEYS[2])
local n = math.min(free, tonumber(ARGV[4]))
local admitted = 0
if n > 0 then
  local users = redis.call('ZRANGE', KEYS[1], 0, n - 1)
  admitted = #users
  if admitted > 0 then
    local until_ms = now + tonumber(ARGV[2])
    local args = {}
    for _, user in ipairs(users) do
      args[#args + 1] = until_ms
      args[#args + 1] = user
    end
    redis.call('ZADD', KEYS[2], unpack(args))
    redis.call('PEXPIRE', KEYS[2], ARGV[2])
    redis.call('ZREMRANGEBYRANK', KEYS[1], 0, admitted - 1)
    redis.call('ZREM', KEYS[4], unpack(users))
  end
end

local waiting = redis.call('ZCARD', KEYS[1])
if waiting == 0 then
  redis.call('DEL', KEYS[4])
end
return {admitted, #stale, waiting}
`;

/**
 * Admission check + seat quota in one atomic step.
 * KEYS[1]=active, KEYS[2]=quota; ARGV[1]=userId, ARGV[2]=now ms, ARGV[3]=seats, ARGV[4]=max per admission
 * Returns remaining quota (>= 0), -1 = not admitted, -2 = quota exceeded.
 */
const TAKE_QUOTA_LUA = `
local exp = redis.call('ZSCORE', KEYS[1], ARGV[1])
if not exp or tonumber(exp) <= tonumber(ARGV[2]) then
  return -1
end
local used = redis.call('INCRBY', KEYS[2], ARGV[3])
if used > tonumber(ARGV[4]) then
  redis.call('DECRBY', KEYS[2], ARGV[3])
  return -2
end
-- The quota lives exactly as long as the admission.
redis.call('PEXPIREAT', KEYS[2], exp)
return tonumber(ARGV[4]) - used
`;

/** KEYS[1]=quota; ARGV[1]=seats. Never recreates an expired quota key. */
const REFUND_QUOTA_LUA = `
if redis.call('EXISTS', KEYS[1]) == 1 then
  return redis.call('DECRBY', KEYS[1], ARGV[1])
end
return 0
`;

type QueueRedis = Redis & {
  queueJoin(numKeys: number, ...keysAndArgs: (string | number)[]): Promise<[0 | 1 | 2, string | number]>;
  queueAdmit(numKeys: number, ...keysAndArgs: (string | number)[]): Promise<[number, number, number]>;
  queueTakeQuota(numKeys: number, ...keysAndArgs: (string | number)[]): Promise<number>;
  queueRefundQuota(numKeys: number, ...keysAndArgs: (string | number)[]): Promise<number>;
};

export type QueueStatus =
  | { status: 'admitted'; admittedUntil: string }
  | { status: 'waiting'; position: number; total: number }
  | { status: 'not_in_queue' }
  /** SalesClosed received for the concert: nothing can be joined or reserved anymore. */
  | { status: 'sales_closed' };

export type QuotaResult =
  | { ok: true; remaining: number }
  | { ok: false; reason: 'not_admitted' | 'quota_exceeded' };

export interface QueueManagerOptions {
  /** How long an admitted user may pick and reserve seats. */
  admissionTtlSec: number;
  /** Max simultaneously admitted users per concert. */
  maxActivePerConcert: number;
  /** Max users moved from the line per tick per concert (smooths load spikes). */
  admitBatchSize: number;
  /** Admit tick period. */
  admitIntervalMs: number;
  /** A waiter that has not polled /queue-status for this long loses their place. */
  heartbeatTimeoutSec: number;
  /** Max seats one user may lock during one admission (across all /reserve calls). */
  maxSeatsPerAdmission: number;
}

export class QueueManager {
  private readonly redis: QueueRedis;
  private timer: NodeJS.Timeout | null = null;
  private stopped = true;

  constructor(
    redis: Redis,
    private readonly opts: QueueManagerOptions,
    private readonly onTickError: (err: unknown) => void = () => undefined,
  ) {
    redis.defineCommand('queueJoin', { lua: JOIN_LUA });
    redis.defineCommand('queueAdmit', { lua: ADMIT_LUA });
    redis.defineCommand('queueTakeQuota', { lua: TAKE_QUOTA_LUA });
    redis.defineCommand('queueRefundQuota', { lua: REFUND_QUOTA_LUA });
    this.redis = redis as QueueRedis;
  }

  private get ttlMs(): number {
    return this.opts.admissionTtlSec * 1000;
  }

  /** Enter the waiting room (idempotent: re-joining keeps the original place). */
  async join(concertId: string, userId: string): Promise<QueueStatus> {
    const [admitted, value] = await this.redis.queueJoin(
      4,
      queueKey(concertId),
      activeKey(concertId),
      closedKey(concertId),
      seenKey(concertId),
      userId,
      Date.now(),
      this.ttlMs,
      this.opts.maxActivePerConcert,
    );
    if (admitted === 2) return { status: 'sales_closed' };
    if (admitted === 1) {
      return { status: 'admitted', admittedUntil: new Date(Number(value)).toISOString() };
    }
    // Waiting: make sure the admit loop visits this concert (idempotent SADD, other slot).
    const [, total] = await Promise.all([
      this.redis.sadd(CONCERTS_INDEX_KEY, concertId),
      this.redis.zcard(queueKey(concertId)),
    ]);
    return { status: 'waiting', position: Number(value) + 1, total };
  }

  /**
   * Hot path, one round trip: ZSCORE + ZRANK + ZCARD, plus the heartbeat
   * (ZADD XX only refreshes users already waiting; it never adds anyone).
   */
  async status(concertId: string, userId: string): Promise<QueueStatus> {
    const now = Date.now();
    const res = await this.redis
      .pipeline()
      .zscore(activeKey(concertId), userId)
      .zrank(queueKey(concertId), userId)
      .zcard(queueKey(concertId))
      .zadd(seenKey(concertId), 'XX', now, userId)
      .exec();
    if (!res) throw new Error('Redis pipeline aborted');
    for (const [err] of res) if (err) throw err;

    const admittedUntil = res[0]![1] as string | null;
    const rank = res[1]![1] as number | null;
    const total = res[2]![1] as number;

    if (admittedUntil !== null && Number(admittedUntil) > now) {
      return { status: 'admitted', admittedUntil: new Date(Number(admittedUntil)).toISOString() };
    }
    if (rank !== null) return { status: 'waiting', position: rank + 1, total };
    return { status: 'not_in_queue' };
  }

  /** Gate for /reserve: checks admission and reserves `seats` of the per-admission quota atomically. */
  async takeSeatQuota(concertId: string, userId: string, seats: number): Promise<QuotaResult> {
    const res = await this.redis.queueTakeQuota(
      2,
      activeKey(concertId),
      quotaKey(concertId, userId),
      userId,
      Date.now(),
      seats,
      this.opts.maxSeatsPerAdmission,
    );
    if (res === -1) return { ok: false, reason: 'not_admitted' };
    if (res === -2) return { ok: false, reason: 'quota_exceeded' };
    return { ok: true, remaining: res };
  }

  /** Give back quota for seats that were not reserved after all (lock conflict / publish failure). */
  async refundSeatQuota(concertId: string, userId: string, seats: number): Promise<void> {
    await this.redis.queueRefundQuota(1, quotaKey(concertId, userId), seats);
  }

  /** Admit the next batch for one concert. Safe to call from many instances at once. */
  async admit(concertId: string): Promise<{ admitted: number; evicted: number }> {
    const [admitted, evicted, waiting] = await this.redis.queueAdmit(
      4,
      queueKey(concertId),
      activeKey(concertId),
      closedKey(concertId),
      seenKey(concertId),
      Date.now(),
      this.ttlMs,
      this.opts.maxActivePerConcert,
      this.opts.admitBatchSize,
      concertId,
      this.opts.heartbeatTimeoutSec * 1000,
      STALE_EVICT_LIMIT,
    );
    if (waiting === 0) {
      // Remove-then-recheck: a join that slipped in between (ZADD, then SADD) puts it back.
      await this.redis.srem(CONCERTS_INDEX_KEY, concertId);
      if ((await this.redis.zcard(queueKey(concertId))) > 0) await this.redis.sadd(CONCERTS_INDEX_KEY, concertId);
    }
    return { admitted, evicted };
  }

  /** Start the periodic admit loop (setTimeout chain: ticks never overlap). */
  start(): void {
    if (!this.stopped) return;
    this.stopped = false;
    const loop = async (): Promise<void> => {
      try {
        const concerts = await this.redis.smembers(CONCERTS_INDEX_KEY);
        await Promise.all(concerts.map((id) => this.admit(id)));
      } catch (err) {
        this.onTickError(err);
      }
      if (!this.stopped) {
        this.timer = setTimeout(() => void loop(), this.opts.admitIntervalMs);
        this.timer.unref();
      }
    };
    void loop();
  }

  stop(): void {
    this.stopped = true;
    if (this.timer) clearTimeout(this.timer);
    this.timer = null;
  }
}
