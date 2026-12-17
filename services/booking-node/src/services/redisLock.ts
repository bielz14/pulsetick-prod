// Redis SET NX EX lock implementation
import type { Redis } from 'ioredis';

/**
 * Key layout. Every per-concert key carries the hash tag {concertId}, so all keys a
 * Lua script touches live in one Redis Cluster slot (scripts declare every key):
 *
 *   seat:{concertId}:{seatId}               STRING userId, TTL = hold + grace  (CLAUDE.md: SET ... NX EX)
 *                                           or "sold:{orderId}" without TTL (OrderPaid)
 *                                           or "sold:presale" without TTL (SalesOpened.soldSeatIds)
 *   seat-holds:{concertId}                  ZSET   member "{seatId}:{userId}", score = hold expiry (ms)
 *   holds:{concertId}:{userId}              ZSET   member seatId, score = hold expiry (ms); key expires
 *                                                  with the user's latest hold. Per-user view of the
 *                                                  same holds (GET /holds); every script that touches
 *                                                  seat-holds keeps it in step.
 *   booking:processed:{concertId}:{eventId} STRING dedup of consumed events
 *   concert:{concertId}:closed              STRING SalesClosed received: no new holds, ever
 *   seat-holds:concerts                     SET    concerts with indexed holds (sweeper's work list;
 *                                                  updated outside scripts — it is in another slot)
 *
 * "eventId" in CLAUDE.md's key pattern means the concert, not the message eventId,
 * so the code calls it concertId to avoid confusion with SeatReserved.eventId.
 * ':' is banned in ids (ID_PATTERN), so "sold:..." never equals a userId.
 *
 * Who ends a hold: core-symfony (PostgreSQL is the arbiter). It announces every
 * expiry, cancel and failed payment as SeatReleased; CoreEventsConsumer then drops
 * the lock here. The Redis TTL is the hold + a grace period, so the lock never
 * disappears before PostgreSQL decided. SeatExpirySweeper only covers holds core
 * never heard of (lapsed past the grace period).
 */
export const seatKey = (concertId: string, seatId: string): string => `seat:{${concertId}}:${seatId}`;
export const holdsKey = (concertId: string): string => `seat-holds:{${concertId}}`;
export const closedKey = (concertId: string): string => `concert:{${concertId}}:closed`;
export const userHoldsKey = (concertId: string, userId: string): string => `holds:{${concertId}}:${userId}`;
const processedKey = (concertId: string, eventId: string): string => `booking:processed:{${concertId}}:${eventId}`;
export const HOLD_CONCERTS_KEY = 'seat-holds:concerts';
/** Seats per markSeatsPreSold call: bounds how long one script blocks Redis. */
const PRESOLD_CHUNK = 1000;

export function holdMember(seatId: string, userId: string): string {
  return `${seatId}:${userId}`;
}

/**
 * All-or-nothing lock of one or more seats. Atomic inside Redis (no GET-then-SET):
 * either every seat is free and all are taken (and indexed), or nothing is written.
 * Returns {} on success, the 1-based indexes of taken seats, or {0} if sales are closed.
 *
 * KEYS[1] = holds index, KEYS[2] = closed flag, KEYS[3] = user holds, KEYS[4..] = seat keys (n)
 * ARGV[1] = userId, ARGV[2] = lock TTL seconds, ARGV[3] = hold expiry ms,
 * ARGV[4..3+n] = index members, ARGV[4+n..3+2n] = seat ids (both in KEYS order)
 */
const LOCK_SEATS_LUA = `
if redis.call('EXISTS', KEYS[2]) == 1 then
  return {0}
end
local n = #KEYS - 3
local taken = {}
for i = 4, #KEYS do
  if redis.call('EXISTS', KEYS[i]) == 1 then
    taken[#taken + 1] = i - 3
  end
end
if #taken > 0 then
  return taken
end
for i = 4, #KEYS do
  redis.call('SET', KEYS[i], ARGV[1], 'NX', 'EX', ARGV[2])
  redis.call('ZADD', KEYS[1], ARGV[3], ARGV[i])
  redis.call('ZADD', KEYS[3], ARGV[3], ARGV[i + n])
end
-- The per-user key lives as long as the user's latest hold (never shortened).
local current = redis.call('PEXPIRETIME', KEYS[3])
if current < 0 or current < tonumber(ARGV[3]) then
  redis.call('PEXPIREAT', KEYS[3], ARGV[3])
end
return taken
`;

/**
 * Compare-and-delete: only the owner may release. Returns number of keys deleted.
 * KEYS[1] = holds index, KEYS[2] = user holds, KEYS[3..] = seat keys (n)
 * ARGV[1] = userId, ARGV[2..1+n] = index members, ARGV[2+n..1+2n] = seat ids
 */
const RELEASE_SEATS_LUA = `
local n = #KEYS - 2
local released = 0
for i = 3, #KEYS do
  if redis.call('GET', KEYS[i]) == ARGV[1] then
    released = released + redis.call('DEL', KEYS[i])
    redis.call('ZREM', KEYS[1], ARGV[i - 1])
    redis.call('ZREM', KEYS[2], ARGV[i - 1 + n])
  end
end
return released
`;

/**
 * Second step of claiming lapsed holds of one concert (the first is a plain
 * ZRANGEBYSCORE). For each candidate: lock gone -> claimed (removed, returned);
 * lock taken by someone else or sold -> stale entry dropped; lock of the same
 * user still alive -> kept. Atomic, so several instances never claim one hold twice.
 *
 * Every entry dropped from the index is dropped from the user's holds key too.
 *
 * KEYS[1] = holds index, KEYS[2..1+n] = seat keys, KEYS[2+n..1+2n] = user holds keys
 * ARGV[1..n] = members, ARGV[n+1..2n] = user ids, ARGV[2n+1..3n] = seat ids (all in the same order)
 * Returns the claimed members.
 */
const CLAIM_LAPSED_LUA = `
local n = (#KEYS - 1) / 2
local out = {}
for j = 1, n do
  local member, user, seat = ARGV[j], ARGV[n + j], ARGV[2 * n + j]
  local seatKey, userKey = KEYS[1 + j], KEYS[1 + n + j]
  if redis.call('ZSCORE', KEYS[1], member) then
    local holder = redis.call('GET', seatKey)
    if not holder then
      redis.call('ZREM', KEYS[1], member)
      redis.call('ZREM', userKey, seat)
      out[#out + 1] = member
    elseif holder ~= user then
      redis.call('ZREM', KEYS[1], member)
      redis.call('ZREM', userKey, seat)
    end
  end
end
return out
`;

/**
 * SeatReleased from core-symfony: drop the lock — but only the hold the event is
 * about. Held by that user, and its expiry (index score) no later than the bound
 * the release can explain (see SeatLockService.releaseHold). A newer hold of the
 * same user survives. Deduplicated by eventId.
 * Returns 0 duplicate, 1 released, 2 nothing to release.
 *
 * KEYS[1] = processed key, KEYS[2] = holds index, KEYS[3] = seat key, KEYS[4] = user holds
 * ARGV[1] = userId, ARGV[2] = member, ARGV[3] = max hold expiry ms, ARGV[4] = dedup ttl, ARGV[5] = seatId
 */
const RELEASE_HOLD_LUA = `
if not redis.call('SET', KEYS[1], '1', 'NX', 'EX', ARGV[4]) then
  return 0
end
local score = redis.call('ZSCORE', KEYS[2], ARGV[2])
local explained = (not score) or tonumber(score) <= tonumber(ARGV[3])
if redis.call('GET', KEYS[3]) == ARGV[1] and explained then
  redis.call('DEL', KEYS[3])
  redis.call('ZREM', KEYS[2], ARGV[2])
  redis.call('ZREM', KEYS[4], ARGV[5])
  return 1
end
if score and explained then
  redis.call('ZREM', KEYS[2], ARGV[2])
  redis.call('ZREM', KEYS[4], ARGV[5])
end
return 2
`;

/**
 * Marks seats sold (no TTL) and drops their holds from the index. Deduplicated by
 * the OrderPaid eventId. Returns 1 when applied, 0 for a duplicate delivery, 2 when
 * sales are closed: SalesClosed already dropped every key of the concert, and a late
 * (or redelivered) OrderPaid must not recreate a sold marker that never expires.
 *
 * KEYS[1] = processed key, KEYS[2] = holds index, KEYS[3] = user holds,
 * KEYS[4..3+n] = seat keys (n), KEYS[4+n] = closed flag
 * ARGV[1] = sold value, ARGV[2] = dedup ttl seconds,
 * ARGV[3..2+n] = index members, ARGV[3+n..2+2n] = seat ids
 */
const MARK_SOLD_LUA = `
if redis.call('EXISTS', KEYS[#KEYS]) == 1 then
  return 2
end
if not redis.call('SET', KEYS[1], '1', 'NX', 'EX', ARGV[2]) then
  return 0
end
local n = #KEYS - 4
for i = 4, 3 + n do
  redis.call('SET', KEYS[i], ARGV[1])
end
for j = 1, n do
  redis.call('ZREM', KEYS[2], ARGV[2 + j])
  redis.call('ZREM', KEYS[3], ARGV[2 + n + j])
end
return 1
`;

/**
 * SalesOpened: seats PostgreSQL already counts as sold when the concert goes on sale
 * (presale, comps). Makes their locks permanent so nobody can hold them. A seat that
 * already carries a sold marker keeps it (its orderId); a hold found on such a seat
 * (core decided — it cannot be live) is replaced and removed from both hold indexes.
 * Nothing is written once the concert is closed (SalesClosed may overtake a re-run).
 * Idempotent; dedup by eventId happens around the chunked calls (markPreSold).
 *
 * KEYS[1] = closed flag, KEYS[2] = holds index, KEYS[3..] = seat keys (n)
 * ARGV[1] = sold value, ARGV[2] = user holds key prefix "holds:{concertId}:",
 * ARGV[3..2+n] = seat ids (KEYS order)
 * Returns -1 if sales are closed, else the number of seats newly marked sold.
 *
 * NOTE: the per-user holds key is derived from the lock owner inside the script (as in
 * USER_HOLDS_LUA); it carries the same {concertId} hash tag, so it is in the same slot.
 */
const MARK_PRESOLD_LUA = `
if redis.call('EXISTS', KEYS[1]) == 1 then
  return -1
end
local marked = 0
for i = 3, #KEYS do
  local current = redis.call('GET', KEYS[i])
  if not current or string.sub(current, 1, 5) ~= 'sold:' then
    local seat = ARGV[i]
    if current then
      redis.call('ZREM', KEYS[2], seat .. ':' .. current)
      redis.call('ZREM', ARGV[2] .. current, seat)
    end
    redis.call('SET', KEYS[i], ARGV[1])
    marked = marked + 1
  end
end
return marked
`;

/**
 * GET /holds: the user's live holds in one round trip. Takes the not yet expired
 * entries (ZRANGEBYSCORE now +inf), checks with one MGET that each seat lock still
 * belongs to the user, and drops entries that don't (lock gone, re-locked by someone
 * else, sold) — from the result and from the key. Expired entries are trimmed too.
 *
 * KEYS[1] = user holds; ARGV[1] = now ms, ARGV[2] = userId, ARGV[3] = seat key prefix
 * Returns a flat list {seatId, expiryMs, ...}.
 *
 * NOTE: the seat keys are derived inside the script (they are only known after the
 * ZRANGEBYSCORE), so they are not declared in KEYS. They carry the same {concertId}
 * hash tag as KEYS[1], so under Redis Cluster they are in the same slot.
 */
const USER_HOLDS_LUA = `
redis.call('ZREMRANGEBYSCORE', KEYS[1], '-inf', '(' .. ARGV[1])
local rows = redis.call('ZRANGEBYSCORE', KEYS[1], ARGV[1], '+inf', 'WITHSCORES')
if #rows == 0 then
  return {}
end
local seatKeys = {}
for i = 1, #rows, 2 do
  seatKeys[#seatKeys + 1] = ARGV[3] .. rows[i]
end
local owners = redis.call('MGET', unpack(seatKeys))
local out = {}
for k = 1, #owners do
  local seat, score = rows[2 * k - 1], rows[2 * k]
  if owners[k] == ARGV[2] then
    out[#out + 1] = seat
    out[#out + 1] = score
  else
    redis.call('ZREM', KEYS[1], seat)
  end
end
return out
`;

/** Custom commands registered via defineCommand (numKeys first, then keys, then args). */
type SeatLockRedis = Redis & {
  lockSeats(numKeys: number, ...keysAndArgs: (string | number)[]): Promise<number[]>;
  releaseSeats(numKeys: number, ...keysAndArgs: string[]): Promise<number>;
  claimLapsedHolds(numKeys: number, ...keysAndArgs: string[]): Promise<string[]>;
  releaseHold(numKeys: number, ...keysAndArgs: (string | number)[]): Promise<0 | 1 | 2>;
  markSeatsSold(numKeys: number, ...keysAndArgs: (string | number)[]): Promise<0 | 1 | 2>;
  markSeatsPreSold(numKeys: number, ...keysAndArgs: string[]): Promise<number>;
  userHolds(numKeys: number, ...keysAndArgs: (string | number)[]): Promise<string[]>;
};

/** A live hold of the current user (GET /holds). */
export interface UserHold {
  seatId: string;
  expiresAt: Date;
}

export type LockResult =
  | { ok: true; expiresAt: Date }
  | { ok: false; reason: 'taken'; takenSeatIds: string[] }
  | { ok: false; reason: 'sales_closed' };

/** A hold whose lock lapsed, claimed by this instance for announcement. */
export interface ExpiredHold {
  concertId: string;
  seatId: string;
  userId: string;
  /** Hold expiry (= index score). */
  expiredAt: Date;
}

export interface SeatLockOptions {
  /** Hold length announced to buyers and core (SeatReserved.expiresAt). */
  ttlSec: number;
  /** Extra Redis TTL on top of the hold: time for core's SeatReleased to arrive. */
  graceSec: number;
}

export class SeatLockService {
  private readonly redis: SeatLockRedis;

  constructor(
    redis: Redis,
    private readonly opts: SeatLockOptions,
  ) {
    // defineCommand uses EVALSHA with automatic EVAL fallback — the script body is
    // sent once per connection, not on every hot-path call.
    redis.defineCommand('lockSeats', { lua: LOCK_SEATS_LUA });
    redis.defineCommand('releaseSeats', { lua: RELEASE_SEATS_LUA });
    redis.defineCommand('claimLapsedHolds', { lua: CLAIM_LAPSED_LUA });
    redis.defineCommand('releaseHold', { lua: RELEASE_HOLD_LUA });
    redis.defineCommand('markSeatsSold', { lua: MARK_SOLD_LUA });
    redis.defineCommand('markSeatsPreSold', { lua: MARK_PRESOLD_LUA });
    redis.defineCommand('userHolds', { lua: USER_HOLDS_LUA });
    this.redis = redis as SeatLockRedis;
  }

  /** Lock one seat (single EVALSHA round trip, lock + index update). */
  lockSeat(concertId: string, seatId: string, userId: string): Promise<LockResult> {
    return this.lockSeats(concertId, [seatId], userId);
  }

  /** Lock several seats atomically (all or nothing). */
  async lockSeats(concertId: string, seatIds: readonly string[], userId: string): Promise<LockResult> {
    // expiresAt is computed before the call so it is never later than the real TTL.
    const expiresAt = new Date(Date.now() + this.opts.ttlSec * 1000);
    const keys = seatIds.map((id) => seatKey(concertId, id));
    const members = seatIds.map((id) => holdMember(id, userId));
    // One round trip: the sweeper work list (another slot, so not inside the script) + the lock.
    const pipeline = this.redis.pipeline() as ReturnType<Redis['pipeline']> & {
      lockSeats(numKeys: number, ...keysAndArgs: (string | number)[]): unknown;
    };
    pipeline.sadd(HOLD_CONCERTS_KEY, concertId);
    pipeline.lockSeats(
      keys.length + 3,
      holdsKey(concertId),
      closedKey(concertId),
      userHoldsKey(concertId, userId),
      ...keys,
      userId,
      this.opts.ttlSec + this.opts.graceSec,
      expiresAt.getTime(),
      ...members,
      ...seatIds,
    );
    const res = await pipeline.exec();
    if (!res) throw new Error('Redis pipeline aborted');
    const [lockErr, taken] = res[1]!;
    if (lockErr) throw lockErr;
    const indexes = taken as number[];
    if (indexes.length === 0) return { ok: true, expiresAt };
    if (indexes[0] === 0) return { ok: false, reason: 'sales_closed' };
    return { ok: false, reason: 'taken', takenSeatIds: indexes.map((i) => seatIds[i - 1]!) };
  }

  /** Release seats held by userId; seats held by others are left untouched. */
  async releaseSeats(concertId: string, seatIds: readonly string[], userId: string): Promise<number> {
    const keys = seatIds.map((id) => seatKey(concertId, id));
    const members = seatIds.map((id) => holdMember(id, userId));
    return this.redis.releaseSeats(
      keys.length + 2,
      holdsKey(concertId),
      userHoldsKey(concertId, userId),
      ...keys,
      userId,
      ...members,
      ...seatIds,
    );
  }

  /** The user's live holds of one concert, verified against the seat locks (one round trip). */
  async getUserHolds(concertId: string, userId: string): Promise<UserHold[]> {
    const flat = await this.redis.userHolds(
      1,
      userHoldsKey(concertId, userId),
      Date.now(),
      userId,
      seatKey(concertId, ''),
    );
    const holds: UserHold[] = [];
    for (let i = 0; i < flat.length; i += 2) {
      holds.push({ seatId: flat[i]!, expiresAt: new Date(Number(flat[i + 1])) });
    }
    return holds;
  }

  /**
   * SeatReleased from core: drop that hold's lock. `maxExpiryMs` bounds the
   * expiry of the hold the release is about (a later hold of the same user is kept).
   */
  async releaseHold(
    eventId: string,
    concertId: string,
    seatId: string,
    userId: string,
    maxExpiryMs: number,
    dedupTtlSec: number,
  ): Promise<'duplicate' | 'released' | 'nothing'> {
    const res = await this.redis.releaseHold(
      4,
      processedKey(concertId, eventId),
      holdsKey(concertId),
      seatKey(concertId, seatId),
      userHoldsKey(concertId, userId),
      userId,
      holdMember(seatId, userId),
      maxExpiryMs,
      dedupTtlSec,
      seatId,
    );
    return res === 0 ? 'duplicate' : res === 1 ? 'released' : 'nothing';
  }

  /** Concerts that may have indexed holds (sweeper work list). */
  concertsWithHolds(): Promise<string[]> {
    return this.redis.smembers(HOLD_CONCERTS_KEY);
  }

  /** Claim holds of one concert whose expiry is at or before `dueMs` (see CLAIM_LAPSED_LUA). */
  async claimExpired(concertId: string, dueMs: number, limit: number): Promise<ExpiredHold[]> {
    const index = holdsKey(concertId);
    const due = await this.redis.zrangebyscore(index, '-inf', dueMs, 'WITHSCORES', 'LIMIT', 0, limit);
    if (due.length === 0) {
      await this.forgetConcertIfIdle(concertId);
      return [];
    }

    const members: string[] = [];
    const users: string[] = [];
    const seats: string[] = [];
    const keys: string[] = [];
    const userKeys: string[] = [];
    const scores = new Map<string, number>();
    for (let i = 0; i < due.length; i += 2) {
      const member = due[i]!;
      const [seatId, userId = ''] = member.split(':') as [string, string?];
      members.push(member);
      users.push(userId);
      seats.push(seatId);
      keys.push(seatKey(concertId, seatId));
      userKeys.push(userHoldsKey(concertId, userId));
      scores.set(member, Number(due[i + 1]));
    }

    const claimed = await this.redis.claimLapsedHolds(
      1 + keys.length * 2,
      index,
      ...keys,
      ...userKeys,
      ...members,
      ...users,
      ...seats,
    );
    return claimed.map((member) => {
      const [seatId, userId] = member.split(':') as [string, string];
      return { concertId, seatId, userId, expiredAt: new Date(scores.get(member)!) };
    });
  }

  /** Put a claimed hold back so a later sweep announces it (used when publishing failed). */
  async restoreExpired(hold: ExpiredHold): Promise<void> {
    await this.redis
      .pipeline()
      .sadd(HOLD_CONCERTS_KEY, hold.concertId)
      .zadd(holdsKey(hold.concertId), 'NX', hold.expiredAt.getTime(), holdMember(hold.seatId, hold.userId))
      .exec();
  }

  /**
   * Mark seats sold for good (OrderPaid). Idempotent per eventId.
   * Returns false if this eventId was already applied.
   */
  async markSold(
    eventId: string,
    orderId: string,
    concertId: string,
    seatIds: readonly string[],
    userId: string,
    dedupTtlSec: number,
  ): Promise<boolean> {
    const keys = seatIds.map((id) => seatKey(concertId, id));
    const members = seatIds.map((id) => holdMember(id, userId));
    const applied = await this.redis.markSeatsSold(
      keys.length + 4,
      processedKey(concertId, eventId),
      holdsKey(concertId),
      userHoldsKey(concertId, userId),
      ...keys,
      closedKey(concertId),
      `sold:${orderId}`,
      dedupTtlSec,
      ...members,
      ...seatIds,
    );
    return applied === 1;
  }

  /**
   * SalesOpened: mark the seats sold before the sale as sold for good. Idempotent per
   * eventId (and by itself: re-marking a sold seat changes nothing). A hall can have
   * tens of thousands of seats, so the script runs per chunk; the eventId is recorded
   * only after every chunk applied, so a failure part-way is simply retried.
   * Returns null for a duplicate, 'closed' if sales are already closed, else the
   * number of seats newly marked sold.
   */
  async markPreSold(
    eventId: string,
    concertId: string,
    seatIds: readonly string[],
    dedupTtlSec: number,
  ): Promise<number | 'closed' | null> {
    const processed = processedKey(concertId, eventId);
    if ((await this.redis.exists(processed)) === 1) return null;
    let marked = 0;
    for (let i = 0; i < seatIds.length; i += PRESOLD_CHUNK) {
      const chunk = seatIds.slice(i, i + PRESOLD_CHUNK);
      const n = await this.redis.markSeatsPreSold(
        chunk.length + 2,
        closedKey(concertId),
        holdsKey(concertId),
        ...chunk.map((id) => seatKey(concertId, id)),
        'sold:presale',
        `holds:{${concertId}}:`,
        ...chunk,
      );
      if (n < 0) return 'closed';
      marked += n;
    }
    await this.redis.set(processed, '1', 'EX', dedupTtlSec);
    return marked;
  }

  /**
   * SalesClosed: the concert sells nothing anymore. Sets the closed flag first (new
   * holds are refused from then on), then deletes every seat lock / sold marker and
   * the holds index of the concert. Idempotent. All keys share the concert's slot,
   * so the SCAN visits one node.
   */
  async closeConcert(concertId: string): Promise<number> {
    await this.redis.set(closedKey(concertId), '1');
    let deleted = 0;
    // Seat locks / sold markers, per-user holds, then the waiting room (line, seen, active, quotas).
    for (const pattern of [`seat:{${concertId}}:*`, `holds:{${concertId}}:*`, `queue:{${concertId}}*`]) {
      let cursor = '0';
      do {
        const [next, keys] = await this.redis.scan(cursor, 'MATCH', pattern, 'COUNT', 500);
        cursor = next;
        if (keys.length > 0) deleted += await this.redis.unlink(...keys);
      } while (cursor !== '0');
    }
    await this.redis.unlink(holdsKey(concertId));
    await this.redis.srem(HOLD_CONCERTS_KEY, concertId);
    // queueManager's CONCERTS_INDEX_KEY (not imported: queueManager imports this module).
    await this.redis.srem('queue:concerts', concertId);
    return deleted;
  }

  isClosed(concertId: string): Promise<boolean> {
    return this.redis.exists(closedKey(concertId)).then((n) => n === 1);
  }

  /**
   * Drop an idle concert from the work list. Remove-then-recheck closes the race
   * with a concurrent lock (which SADDs before indexing): if a hold appeared
   * meanwhile, the concert goes back in.
   */
  private async forgetConcertIfIdle(concertId: string): Promise<void> {
    if ((await this.redis.zcard(holdsKey(concertId))) > 0) return;
    await this.redis.srem(HOLD_CONCERTS_KEY, concertId);
    if ((await this.redis.zcard(holdsKey(concertId))) > 0) await this.redis.sadd(HOLD_CONCERTS_KEY, concertId);
  }
}
