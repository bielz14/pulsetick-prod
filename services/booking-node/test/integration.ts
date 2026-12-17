/**
 * Integration test against real Redis + RabbitMQ (docker compose up redis rabbitmq).
 *
 *   npm run test:integration
 *
 * Spawns booking-node with short TTLs, drives it over HTTP, and inspects Redis keys
 * and the events actually published to RabbitMQ. All data uses concert ids starting
 * with "itest"; it is removed at the end.
 *
 * Isolation, two layers:
 *  - test/isolation.ts: RabbitMQ vhost "pulsetick-test" (created on the fly via the
 *    management API) and Redis DB 15. Shared vhost "/" / Redis DB 0 are refused unless
 *    ALLOW_SHARED_BROKER=1.
 *  - Per-run RabbitMQ names: the server gets its own exchange, DLX and OrderPaid queue
 *    (`${RUN}.events`, `${RUN}.events.dlx`, `${RUN}.order-paid`) via EVENTS_EXCHANGE /
 *    RABBITMQ_DLX / ORDER_PAID_QUEUE, and the test publishes and listens only there.
 *    Nothing is ever published to pulsetick.events, so no other service's queue can
 *    receive a test message, even with ALLOW_SHARED_BROKER=1. Everything is deleted in
 *    `finally`, also when the run fails.
 */
import { spawn, type ChildProcess } from 'node:child_process';
import { randomUUID } from 'node:crypto';
import amqp, { type Channel, type ChannelModel, type ConsumeMessage } from 'amqplib';
import { Redis } from 'ioredis';
import { SignJWT, exportSPKI, generateKeyPair, type CryptoKey } from 'jose';
import { SeatLockService } from '../src/services/redisLock.js';
import { contractErrors, loadContract } from './contract.js';
import { DEFAULT_RABBITMQ_URL, DEFAULT_REDIS_URL, assertIsolated, ensureVhost, redisDbOf, vhostOf } from './isolation.js';

// Own env names: REDIS_URL / RABBITMQ_URL in a shell usually point at the shared dev brokers.
const REDIS_URL = process.env.TEST_REDIS_URL ?? DEFAULT_REDIS_URL;
const RABBITMQ_URL = process.env.TEST_RABBITMQ_URL ?? DEFAULT_RABBITMQ_URL;
const PORT = 3191;
const BASE = `http://127.0.0.1:${PORT}`;
const RUN = `itest${Date.now().toString(36)}`;

// Per-run RabbitMQ topology (never the services' pulsetick.events).
const EXCHANGE = `${RUN}.events`;
const DLX = `${RUN}.events.dlx`;
const ORDER_PAID_QUEUE = `${RUN}.order-paid`;
const ORDER_PAID_DLQ = `${ORDER_PAID_QUEUE}.dlq`; // CoreEventsConsumer derives it as `${queue}.dlq`

// ------------------------------------------------------------------ auth (docs/api-contracts/auth.md)
// The test plays core-symfony: its own RS256 key pair; the server gets the public half
// as JWT_PUBLIC_KEY_PEM (which wins over a JWT_PUBLIC_KEY_FILE from the shell).
const { privateKey: SIGNING_KEY, publicKey: VERIFY_KEY } = await generateKeyPair('RS256', { extractable: true });
const PUBLIC_PEM = await exportSPKI(VERIFY_KEY);

interface TokenOpts {
  key?: CryptoKey | Uint8Array;
  alg?: string;
  iss?: string;
  aud?: string | string[];
  sub?: string;
  iatOffsetSec?: number;
  ttlSec?: number;
  jti?: string | null;
}
/** Access token exactly as auth.md §2 describes, with knobs to break single claims. */
async function makeToken(userId: string, o: TokenOpts = {}): Promise<string> {
  const now = Math.floor(Date.now() / 1000) + (o.iatOffsetSec ?? 0);
  const jwt = new SignJWT({})
    .setProtectedHeader({ alg: o.alg ?? 'RS256', typ: 'JWT' })
    .setIssuer(o.iss ?? 'pulsetick-core')
    .setAudience(o.aud ?? 'pulsetick')
    .setSubject(o.sub ?? userId)
    .setIssuedAt(now)
    .setExpirationTime(now + (o.ttlSec ?? 900));
  if (o.jti !== null) jwt.setJti(o.jti ?? randomUUID());
  return jwt.sign(o.key ?? SIGNING_KEY);
}
const tokens = new Map<string, string>();
async function tokenOf(userId: string): Promise<string> {
  let t = tokens.get(userId);
  if (!t) tokens.set(userId, (t = await makeToken(userId)));
  return t;
}

const SERVER_ENV = {
  PORT: String(PORT),
  LOG_LEVEL: 'warn',
  REDIS_URL,
  RABBITMQ_URL,
  EVENTS_EXCHANGE: EXCHANGE,
  RABBITMQ_DLX: DLX,
  ORDER_PAID_QUEUE,
  JWT_PUBLIC_KEY_PEM: PUBLIC_PEM,
  SEAT_LOCK_TTL_SEC: '4',
  HOLD_GRACE_SEC: '2',
  QUEUE_ADMISSION_TTL_SEC: '10',
  QUEUE_MAX_ACTIVE: '2',
  QUEUE_ADMIT_INTERVAL_MS: '300',
  QUEUE_HEARTBEAT_TIMEOUT_SEC: '3',
  MAX_SEATS_PER_ADMISSION: '3',
  EXPIRY_SWEEP_INTERVAL_MS: '300',
};

// ------------------------------------------------------------------ tiny harness
let passed = 0;
const failures: string[] = [];
function check(name: string, cond: boolean, detail?: unknown): void {
  if (cond) {
    passed++;
    console.log(`  ok   ${name}`);
  } else {
    failures.push(name);
    console.log(`  FAIL ${name}`, detail === undefined ? '' : JSON.stringify(detail));
  }
}
const sleep = (ms: number) => new Promise((r) => setTimeout(r, ms));
async function waitFor(fn: () => boolean | Promise<boolean>, timeoutMs: number): Promise<boolean> {
  const end = Date.now() + timeoutMs;
  while (Date.now() < end) {
    if (await fn()) return true;
    await sleep(100);
  }
  return fn();
}

async function http(
  method: string,
  path: string,
  body?: unknown,
  token?: string,
): Promise<{ status: number; json: any; headers: Headers }> {
  const headers: Record<string, string> = {};
  if (body) headers['content-type'] = 'application/json';
  if (token) headers.authorization = `Bearer ${token}`;
  const res = await fetch(BASE + path, { method, headers, body: body ? JSON.stringify(body) : undefined });
  const text = await res.text();
  return { status: res.status, json: text ? JSON.parse(text) : null, headers: res.headers };
}
// userId is never sent in the request any more: it travels only as the token's `sub`.
const join = async (concertId: string, userId: string) => http('POST', '/queue/join', { concertId }, await tokenOf(userId));
const status = async (concertId: string, userId: string) =>
  http('GET', `/queue-status?concertId=${concertId}`, undefined, await tokenOf(userId));
const holdsOf = async (concertId: string, userId: string) =>
  http('GET', `/holds?concertId=${concertId}`, undefined, await tokenOf(userId));
/** Seat ids listed by GET /holds, sorted. */
const heldSeats = async (concertId: string, userId: string): Promise<string> =>
  ((await holdsOf(concertId, userId)).json?.seats ?? []).map((s: { seatId: string }) => s.seatId).sort().join();
const reserve = async (concertId: string, userId: string, seatIds: string[]) =>
  http('POST', '/reserve', { concertId, seatIds }, await tokenOf(userId));

// ------------------------------------------------------------------ event capture
interface Captured {
  routingKey: string;
  body: Record<string, unknown>;
  props: ConsumeMessage['properties'];
}
const events: Captured[] = [];
const eventsOf = (type: string, concertId: string) =>
  events.filter((e) => e.routingKey === type && e.body.concertId === concertId);

// Body rules come from docs/api-contracts/events.json itself (test/contract.ts).
const CONTRACT = loadContract();
/** Contract errors of a captured event: body per events.json + transport properties. */
function contractProblems(e: Captured): string[] {
  const errors = contractErrors(CONTRACT, e.routingKey, e.body);
  if (e.props.messageId !== e.body.eventId) errors.push('messageId != eventId');
  if (e.props.type !== e.routingKey) errors.push('type != routing key');
  if (e.props.deliveryMode !== 2) errors.push('not persistent');
  if (e.props.contentType !== 'application/json') errors.push('contentType != application/json');
  return errors;
}
function matchesContract(e: Captured): boolean {
  return contractProblems(e).length === 0;
}
/** All published events of this run, every type — checked once at the end. */
function checkAllPublishedEvents(): void {
  const ours = events.filter((e) => String(e.body.concertId).startsWith(RUN) && e.props.appId === 'booking-node');
  const bad = ours.map((e) => ({ event: e.routingKey, problems: contractProblems(e) })).filter((r) => r.problems.length);
  check(`every published event matches events.json (${ours.length} events)`, ours.length > 0 && bad.length === 0, bad.slice(0, 3));
}

/** The validator must reject what the consumers would choke on, or the contract check proves nothing. */
function checkContractValidator(): void {
  console.log('\n[0] Contract validator self-check (events.json)');
  const ok = {
    eventId: randomUUID(), concertId: 'c', seatId: 's', userId: 'u',
    reason: 'expired', releasedAt: '2026-11-19T10:00:00.000Z',
  };
  check('valid SeatReleased accepted', contractErrors(CONTRACT, 'SeatReleased', ok).length === 0, contractErrors(CONTRACT, 'SeatReleased', ok));
  const rejects: Array<[string, Record<string, unknown>]> = [
    ['eventId not a uuid', { ...ok, eventId: 'evt-1' }],
    ['date without zone', { ...ok, releasedAt: '2026-11-19 10:00:00' }],
    ['offset in basic form', { ...ok, releasedAt: '2026-11-19T10:00:00+0300' }],
    ['no seconds', { ...ok, releasedAt: '2026-11-19T10:00Z' }],
    ['unknown reason', { ...ok, reason: 'refunded' }],
    ['missing field', { ...ok, userId: undefined }],
    ['extra field', { ...ok, extra: 1 }],
  ];
  for (const [name, body] of rejects) {
    check(`rejects: ${name}`, contractErrors(CONTRACT, 'SeatReleased', JSON.parse(JSON.stringify(body))).length > 0);
  }
  const paid = { eventId: randomUUID(), orderId: 'o', concertId: 'c', seatIds: ['a', 7], userId: 'u' };
  check('rejects: non-string in OrderPaid.seatIds', contractErrors(CONTRACT, 'OrderPaid', paid).length > 0);
}

// ------------------------------------------------------------------ server
function startServer(env: Record<string, string>): ChildProcess {
  const child = spawn(process.execPath, ['--import', 'tsx', 'src/server.ts'], {
    cwd: new URL('..', import.meta.url),
    env: { ...process.env, ...env },
    stdio: ['ignore', 'pipe', 'pipe'],
  });
  child.stdout!.on('data', (d: Buffer) => process.stdout.write(`    [server] ${d}`));
  child.stderr!.on('data', (d: Buffer) => process.stdout.write(`    [server:err] ${d}`));
  return child;
}

/** Kill a server and wait until it is really gone: a live instance holds a consumer on
 *  the per-run queue and would re-declare the topology on reconnect. */
async function stopServer(child: ChildProcess | null): Promise<void> {
  if (!child || child.exitCode !== null || child.signalCode !== null) return;
  const exited = new Promise<void>((resolve) => child.once('exit', () => resolve()));
  child.kill();
  await Promise.race([exited, sleep(5000)]);
}

async function main(): Promise<void> {
  assertIsolated(RABBITMQ_URL, REDIS_URL);
  await ensureVhost(RABBITMQ_URL);
  console.log(`isolated: RabbitMQ vhost "${vhostOf(RABBITMQ_URL)}", Redis DB ${redisDbOf(REDIS_URL)}`);

  const redis = new Redis(REDIS_URL);
  let conn: ChannelModel | null = null;
  let server: ChildProcess | null = null;
  let server2: ChildProcess | null = null;
  try {
    checkContractValidator();
    console.log(`\nper-run topology: exchange ${EXCHANGE}, DLX ${DLX}, queue ${ORDER_PAID_QUEUE}`);

    conn = await amqp.connect(RABBITMQ_URL);
    const ch = await conn.createConfirmChannel();
    // Same arguments as the server's assertExchange, so the declarations don't conflict.
    await ch.assertExchange(EXCHANGE, 'topic', { durable: true });
    const { queue: tap } = await ch.assertQueue('', { exclusive: true, autoDelete: true });
    await ch.bindQueue(tap, EXCHANGE, '#');
    await ch.consume(
      tap,
      (m) => {
        if (!m) return;
        events.push({ routingKey: m.fields.routingKey, body: JSON.parse(m.content.toString()), props: m.properties });
      },
      { noAck: true },
    );

    server = startServer(SERVER_ENV);
    const up = await waitFor(async () => (await http('GET', '/health').catch(() => ({ status: 0 }))).status === 200, 20_000);
    check('server starts, /health = 200', up);
    if (!up) throw new Error('server did not start');

    // ---------------------------------------------------------------- Lua: lock atomicity under contention
    console.log('\n[1] Seat lock atomicity (direct SeatLockService, 200 concurrent callers)');
    {
      const locks = new SeatLockService(redis, { ttlSec: 30, graceSec: 0 });
      const c = `${RUN}race`;
      const res = await Promise.all(Array.from({ length: 200 }, (_, i) => locks.lockSeats(c, ['X1'], `racer${i}`)));
      const winners = res.filter((r) => r.ok).length;
      check('exactly one of 200 concurrent lockSeats wins', winners === 1, { winners });

      // Overlapping multi-seat requests: every seat must end up with exactly one owner,
      // and each winner must own ALL its seats (all-or-nothing).
      const reqs = Array.from({ length: 50 }, (_, i) => ({ user: `m${i}`, seats: [`S${i % 5}`, `S${(i + 1) % 5}`, `S${(i + 2) % 5}`] }));
      const multi = await Promise.all(reqs.map((r) => locks.lockSeats(c, r.seats, r.user)));
      const owners = await redis.mget(...[0, 1, 2, 3, 4].map((i) => `seat:{${c}}:S${i}`));
      const winnersOk = reqs.every((r, i) =>
        !multi[i]!.ok || r.seats.every((s) => owners[Number(s.slice(1))] === r.user),
      );
      const losersClean = reqs.every((r, i) => multi[i]!.ok || !owners.includes(r.user));
      check('multi-seat lock: winners own all their seats', winnersOk, owners);
      check('multi-seat lock: losers own nothing (no partial locks)', losersClean, owners);

      const released = await locks.releaseSeats(c, ['X1'], 'not-the-owner');
      check('release by non-owner deletes nothing', released === 0);
    }

    // ---------------------------------------------------------------- waiting room
    console.log('\n[2] Waiting room (max active = 2, heartbeat timeout = 3s, admission TTL = 10s)');
    const Q = `${RUN}queue`;
    {
      const j1 = await join(Q, 'u1');
      const j2 = await join(Q, 'u2');
      const j3 = await join(Q, 'u3');
      const j4 = await join(Q, 'u4');
      check('u1, u2 admitted immediately (fast path)', j1.json.status === 'admitted' && j2.json.status === 'admitted', [j1.json, j2.json]);
      check('u3 waits at position 1', j3.json.status === 'waiting' && j3.json.position === 1, j3.json);
      check('u4 waits at position 2 of 2', j4.json.position === 2 && j4.json.total === 2, j4.json);
      const j3again = await join(Q, 'u3');
      check('re-join keeps the place (idempotent ZADD NX)', j3again.json.position === 1, j3again.json);
      check('/reserve while waiting -> 403', (await reserve(Q, 'u3', ['Z1'])).status === 403);
      const s = await status(Q, 'u9');
      check('unknown user -> not_in_queue', s.json.status === 'not_in_queue', s.json);
    }

    // u3 keeps polling (heartbeat), u4 goes silent; runs in the background while [3] executes.
    const queueScenario = (async () => {
      const t0 = Date.now();
      let u3Admitted = false;
      let u4Evicted = false;
      let u3PosAfterEviction: number | null = null;
      while (Date.now() - t0 < 16_000 && !u3Admitted) {
        const s3 = await status(Q, 'u3');
        if (s3.json.status === 'admitted') u3Admitted = true;
        if (!u4Evicted) {
          const n = await redis.zscore(`queue:{${Q}}`, 'u4');
          if (n === null) {
            u4Evicted = true;
            u3PosAfterEviction = s3.json.position ?? null;
          }
        }
        await sleep(700);
      }
      return { u3Admitted, u4Evicted, u3PosAfterEviction, elapsed: Date.now() - t0 };
    })();

    // ---------------------------------------------------------------- reserve + publish
    console.log('\n[3] /reserve, SeatReserved publishing, quota, conflicts');
    const S = `${RUN}seats`;
    await join(S, 'a');
    await join(S, 'b');
    {
      const r1 = await reserve(S, 'a', ['A1', 'A2']);
      check('a reserves A1,A2 -> 201', r1.status === 201, r1);
      const [v1, v2, ttl] = await Promise.all([redis.get(`seat:{${S}}:A1`), redis.get(`seat:{${S}}:A2`), redis.ttl(`seat:{${S}}:A1`)]);
      check('Redis: seat keys hold the owner, TTL = hold 4s + grace 2s', v1 === 'a' && v2 === 'a' && ttl > 4 && ttl <= 6, { v1, v2, ttl });

      const r2 = await reserve(S, 'b', ['A2', 'A3']);
      check('b reserves A2,A3 -> 409 with takenSeatIds=[A2]', r2.status === 409 && JSON.stringify(r2.json.takenSeatIds) === '["A2"]', r2);
      check('all-or-nothing: A3 stays free', (await redis.exists(`seat:{${S}}:A3`)) === 0);
      check('quota refunded after 409', (await redis.get(`queue:{${S}}:quota:b`)) === null || (await redis.get(`queue:{${S}}:quota:b`)) === '0');

      const r3 = await reserve(S, 'a', ['B1']);
      check('a takes 3rd seat (limit 3) -> 201', r3.status === 201, r3);
      const r4 = await reserve(S, 'a', ['B2']);
      check('a takes 4th seat -> 403 limit per admission', r4.status === 403 && /limit/i.test(r4.json.error), r4);
      const bad = await reserve(S, 'a', ['bad:id']);
      check('invalid seat id rejected by schema -> 400', bad.status === 400);

      const h = await holdsOf(S, 'a');
      const a1Hold = h.json.seats?.find((s: { seatId: string }) => s.seatId === 'A1');
      check('GET /holds -> 200 { concertId, seats: A1, A2, B1 }', h.status === 200 && h.json.concertId === S && (await heldSeats(S, 'a')) === 'A1,A2,B1', h.json);
      check('GET /holds: expiresAt = the reservation expiresAt', a1Hold?.expiresAt === r1.json.expiresAt, [a1Hold, r1.json.expiresAt]);
      check('GET /holds: Cache-Control no-store', h.headers.get('cache-control') === 'no-store');
      const holdsTtl = await redis.pttl(`holds:{${S}}:a`);
      check('holds:{c}:{u} TTL = hold time (<= 4s), not hold + grace', holdsTtl > 0 && holdsTtl <= 4000, holdsTtl);
      check('failed (409) reservation leaves no holds for b', (await redis.exists(`holds:{${S}}:b`)) === 0);

      await waitFor(() => eventsOf('SeatReserved', S).length >= 3, 3000);
      const reserved = eventsOf('SeatReserved', S);
      check('3 SeatReserved published (A1, A2, B1)', reserved.length === 3, reserved.map((e) => e.body.seatId));
      check('SeatReserved: exact contract fields + messageId/type/persistent', reserved.length > 0 && reserved.every(matchesContract), reserved[0]);
      const a1 = reserved.find((e) => e.body.seatId === 'A1');
      check('SeatReserved.expiresAt = response expiresAt (ISO-8601)', a1?.body.expiresAt === r1.json.expiresAt && !Number.isNaN(Date.parse(String(a1?.body.expiresAt))), [a1?.body.expiresAt, r1.json.expiresAt]);
    }

    // ---------------------------------------------------------------- OrderPaid consumer
    console.log('\n[4] OrderPaid consumer (sold seats, dedup, dead-lettering)');
    {
      await reserve(S, 'b', ['C1']);
      const orderEventId = randomUUID();
      const orderPaid = { eventId: orderEventId, orderId: `${RUN}-order1`, concertId: S, seatIds: ['C1'], userId: 'b' };
      const publish = (body: unknown, routingKey = 'OrderPaid') =>
        new Promise<void>((res, rej) =>
          ch.publish(EXCHANGE, routingKey, Buffer.from(JSON.stringify(body)), { persistent: true, contentType: 'application/json', messageId: `${RUN}-${randomUUID()}` }, (e) => (e ? rej(e) : res())),
        );
      await publish(orderPaid);
      const sold = await waitFor(async () => (await redis.get(`seat:{${S}}:C1`)) === `sold:${RUN}-order1`, 5000);
      check('OrderPaid -> seat value sold:{orderId}', sold, await redis.get(`seat:{${S}}:C1`));
      check('sold seat has no TTL', (await redis.ttl(`seat:{${S}}:C1`)) === -1);
      check('sold seat removed from holds index', (await redis.zscore(`seat-holds:{${S}}`, 'C1:b')) === null);
      check('sold seat removed from holds:{c}:{u}', (await redis.zscore(`holds:{${S}}:b`, 'C1')) === null);
      check('GET /holds no longer lists the sold seat', (await heldSeats(S, 'b')) === '');
      check('dedup key stored for eventId', (await redis.exists(`booking:processed:{${S}}:${orderEventId}`)) === 1);
      check('reserving a sold seat -> 409', (await reserve(S, 'b', ['C1'])).status === 409);

      await publish(orderPaid); // duplicate delivery: must be a no-op
      await sleep(500);
      check('duplicate OrderPaid: still sold, no error', (await redis.get(`seat:{${S}}:C1`)) === `sold:${RUN}-order1`);

      const dlqBefore = (await ch.checkQueue(ORDER_PAID_DLQ)).messageCount;
      await publish({ eventId: 'not-a-uuid', concertId: S });
      const dead = await waitFor(async () => (await ch.checkQueue(ORDER_PAID_DLQ)).messageCount === dlqBefore + 1, 5000);
      check(`malformed OrderPaid dead-lettered to ${ORDER_PAID_DLQ}`, dead);
    }

    // ---------------------------------------------------------------- expiry sweeper
    console.log('\n[5] Safety net: hold core never ended -> SeatReleased { reason: "expired" } after hold 4s + grace 2s');
    {
      const ok = await waitFor(() => eventsOf('SeatReleased', S).filter((e) => e.body.reason === 'expired').length >= 3, 12_000);
      const expired = eventsOf('SeatReleased', S).filter((e) => e.body.reason === 'expired');
      check('SeatReleased expired for A1, A2, B1 (and not for sold C1)', ok && expired.map((e) => e.body.seatId).sort().join() === 'A1,A2,B1', expired.map((e) => e.body.seatId));
      check('SeatReleased: exact contract fields + messageId/type/persistent', expired.length > 0 && expired.every(matchesContract), expired[0]);
      const a1Res = eventsOf('SeatReserved', S).find((e) => e.body.seatId === 'A1');
      const a1Rel = expired.find((e) => e.body.seatId === 'A1');
      check('releasedAt equals the hold expiresAt', a1Rel?.body.releasedAt === a1Res?.body.expiresAt, [a1Rel?.body.releasedAt, a1Res?.body.expiresAt]);
      check('each expired hold announced once', new Set(expired.map((e) => e.body.seatId)).size === expired.length);
    }

    // ---------------------------------------------------------------- SeatReleased from core
    console.log('\n[5b] SeatReleased from core (PostgreSQL decided) -> Redis lock dropped, newer holds kept');
    const publishEvent = (routingKey: string, body: unknown) =>
      new Promise<void>((res, rej) =>
        ch.publish(EXCHANGE, routingKey, Buffer.from(JSON.stringify(body)), { persistent: true, contentType: 'application/json', messageId: randomUUID() }, (e) => (e ? rej(e) : res())),
      );
    const R = `${RUN}rel`;
    {
      await join(R, 'r');
      check('r reserves R1, R2 -> 201', (await reserve(R, 'r', ['R1', 'R2'])).status === 201);
      await publishEvent('SeatReleased', { eventId: randomUUID(), concertId: R, seatId: 'R1', userId: 'r', reason: 'cancelled', releasedAt: new Date().toISOString() });
      const dropped = await waitFor(async () => (await redis.exists(`seat:{${R}}:R1`)) === 0, 5000);
      check('cancelled by core -> lock dropped at once (not after TTL)', dropped);
      check('dropped hold left the index', (await redis.zscore(`seat-holds:{${R}}`, 'R1:r')) === null);
      check('dropped hold left holds:{c}:{u}, R2 still there', (await redis.zscore(`holds:{${R}}:r`, 'R1')) === null && (await redis.zscore(`holds:{${R}}:r`, 'R2')) !== null);
      check('GET /holds after core release -> R2 only', (await heldSeats(R, 'r')) === 'R2');
      // A release about an OLD hold (expired an hour ago) must not touch the current one.
      await publishEvent('SeatReleased', { eventId: randomUUID(), concertId: R, seatId: 'R2', userId: 'r', reason: 'expired', releasedAt: new Date(Date.now() - 3_600_000).toISOString() });
      await sleep(700);
      check('stale release (older hold) -> current lock kept', (await redis.get(`seat:{${R}}:R2`)) === 'r');
      check('stale release -> current hold kept in holds:{c}:{u}', (await redis.zscore(`holds:{${R}}:r`, 'R2')) !== null);
      check('seat bookable again after core release', (await reserve(R, 'r', ['R1'])).status === 201);
    }

    // ---------------------------------------------------------------- SalesClosed
    console.log('\n[5c] SalesClosed -> every key of the concert dropped, joins and holds refused (410)');
    {
      // Precondition, so the "nothing left" check below really covers holds:{c}:{u}.
      check('holds:{c}:{u} exists before close', (await redis.exists(`holds:{${R}}:r`)) === 1);
      await publishEvent('SalesClosed', { eventId: randomUUID(), concertId: R, closedAt: new Date().toISOString() });
      const closed = await waitFor(async () => (await redis.exists(`concert:{${R}}:closed`)) === 1, 5000);
      check('closed flag set', closed);
      // closeConcert sets the flag first and deletes afterwards: wait for the deletion.
      // booking:processed:* dedup keys stay on purpose (own TTL, guard redeliveries).
      const remaining = async () =>
        (await redis.keys(`*{${R}}*`)).filter((k) => !k.startsWith(`booking:processed:{${R}}:`));
      const cleared = await waitFor(async () => (await remaining()).join() === `concert:{${R}}:closed`, 5000);
      check('no seat / queue / index / holds keys left (only the flag)', cleared, await remaining());
      const j = await join(R, 'r2');
      check('join after close -> 410 sales_closed', j.status === 410 && j.json.status === 'sales_closed', j);
      check('reserve after close -> 403 (not admitted) or 410', [403, 410].includes((await reserve(R, 'r', ['R3'])).status));
      const locks = new SeatLockService(redis, { ttlSec: 30, graceSec: 0 });
      const direct = await locks.lockSeats(R, ['R9'], 'x');
      check('lock script refuses a closed concert', !direct.ok && direct.reason === 'sales_closed', direct);
    }

    // ---------------------------------------------------------------- SalesOpened
    console.log('\n[5d] SalesOpened -> seats sold before the sale become permanent locks');
    {
      const P = `${RUN}presale`;
      await join(P, 'h');
      await join(P, 'x');
      check('h holds P2 -> 201',(await reserve(P, 'h', ['P2'])).status === 201);
      await redis.set(`seat:{${P}}:P4`, `sold:${RUN}-order-p4`); // already sold by an earlier OrderPaid
      const opened = { eventId: randomUUID(), concertId: P, soldSeatIds: ['P1', 'P2', 'P4'], openedAt: new Date().toISOString() };
      await publishEvent('SalesOpened', opened);
      const applied = await waitFor(async () => (await redis.get(`seat:{${P}}:P1`)) === 'sold:presale', 5000);
      check('pre-sold seat P1 -> sold:presale', applied);
      check('pre-sold lock has no TTL', (await redis.ttl(`seat:{${P}}:P1`)) === -1);
      // core is the arbiter: a hold on a seat it counts as sold cannot be live.
      check('hold on a pre-sold seat replaced by sold', (await redis.get(`seat:{${P}}:P2`)) === 'sold:presale');
      check('replaced hold left both indexes', (await redis.zscore(`seat-holds:{${P}}`, 'P2:h')) === null && (await redis.zscore(`holds:{${P}}:h`, 'P2')) === null);
      check('existing sold marker keeps its orderId', (await redis.get(`seat:{${P}}:P4`)) === `sold:${RUN}-order-p4`);
      check('reserving a pre-sold seat -> 409', (await reserve(P, 'x', ['P1'])).status === 409);
      check('other seats still bookable -> 201', (await reserve(P, 'x', ['P3'])).status === 201);

      await redis.del(`seat:{${P}}:P1`);
      await publishEvent('SalesOpened', opened); // redelivery: deduplicated by eventId
      await sleep(700);
      check('duplicate SalesOpened is a no-op', (await redis.exists(`seat:{${P}}:P1`)) === 0);

      const empty = { eventId: randomUUID(), concertId: P, soldSeatIds: [], openedAt: new Date().toISOString() };
      await publishEvent('SalesOpened', empty);
      await sleep(500);
      check('empty soldSeatIds accepted (not dead-lettered)', (await redis.exists(`booking:processed:{${P}}:${empty.eventId}`)) === 1);

      // R was closed in [5c]: a late SalesOpened must not resurrect any key.
      await publishEvent('SalesOpened', { eventId: randomUUID(), concertId: R, soldSeatIds: ['R5'], openedAt: new Date().toISOString() });
      await sleep(700);
      check('SalesOpened after SalesClosed writes nothing', (await redis.exists(`seat:{${R}}:R5`)) === 0);

      const dlqBefore = (await ch.checkQueue(ORDER_PAID_DLQ)).messageCount;
      await publishEvent('SalesOpened', { eventId: randomUUID(), concertId: P, soldSeatIds: ['bad:id'], openedAt: new Date().toISOString() });
      const dead = await waitFor(async () => (await ch.checkQueue(ORDER_PAID_DLQ)).messageCount === dlqBefore + 1, 5000);
      check(`malformed SalesOpened dead-lettered to ${ORDER_PAID_DLQ}`, dead);
    }

    // ---------------------------------------------------------------- queue scenario result
    console.log('\n[2b] Waiting room over time');
    {
      const r = await queueScenario;
      check('silent waiter u4 evicted by heartbeat timeout', r.u4Evicted, r);
      check('after eviction u3 still at position 1', r.u3PosAfterEviction === 1, r);
      check('u3 admitted once an admission slot expired (~10s)', r.u3Admitted, r);
      check('/reserve after admission -> 201', (await reserve(Q, 'u3', ['Q1'])).status === 201);
    }

    // ---------------------------------------------------------------- auth
    console.log('\n[7] JWT auth (docs/api-contracts/auth.md §4, §7)');
    {
      const A = `${RUN}auth`;
      const body = { concertId: A, seatIds: ['T1'] };
      const call = (token?: string) => http('POST', '/reserve', body, token);

      const none = await call();
      check('no token -> 401 token_missing', none.status === 401 && none.json.error === 'token_missing', none.json);
      check('401 carries WWW-Authenticate: Bearer realm="pulsetick"', none.headers.get('www-authenticate') === 'Bearer realm="pulsetick"', none.headers.get('www-authenticate'));
      check('401 body has error + message (auth.md §7)', typeof none.json.message === 'string' && Object.keys(none.json).sort().join() === 'error,message', none.json);
      const basic = await fetch(BASE + '/queue-status?concertId=' + A, { headers: { authorization: 'Basic Zm9vOmJhcg==' } });
      check('non-Bearer scheme -> 401 token_missing', basic.status === 401 && (await basic.json()).error === 'token_missing');
      const noAuthBadBody = await http('POST', '/reserve', { nonsense: true });
      check('auth runs before validation: no token + bad body -> 401, not 400', noAuthBadBody.status === 401, noAuthBadBody.status);
      check('/health stays public', (await http('GET', '/health')).status === 200);

      const invalid: Array<[string, Promise<string>]> = [
        ['garbage token', Promise.resolve('not.a.jwt')],
        ['signed with a foreign key', generateKeyPair('RS256').then((kp) => makeToken('mallory', { key: kp.privateKey }))],
        ['alg confusion: HS256 keyed with the public PEM', makeToken('mallory', { alg: 'HS256', key: new TextEncoder().encode(PUBLIC_PEM) })],
        ['wrong iss', makeToken('mallory', { iss: 'evil-core' })],
        ['wrong aud', makeToken('mallory', { aud: 'other-app' })],
        ['sub with ":" (would break Redis keys)', makeToken('x', { sub: 'a:b' })],
        ['missing jti', makeToken('mallory', { jti: null })],
        ['iat 2 min in the future', makeToken('mallory', { iatOffsetSec: 120 })],
      ];
      for (const [name, tokenP] of invalid) {
        const r = await call(await tokenP);
        check(`${name} -> 401 token_invalid`, r.status === 401 && r.json.error === 'token_invalid', r.json);
      }
      const unsigned = `${Buffer.from('{"alg":"none","typ":"JWT"}').toString('base64url')}.${Buffer.from(JSON.stringify({ iss: 'pulsetick-core', aud: 'pulsetick', sub: 'mallory', iat: Math.floor(Date.now() / 1000), exp: Math.floor(Date.now() / 1000) + 900, jti: 'x' })).toString('base64url')}.`;
      const rNone = await call(unsigned);
      check('alg "none" (unsigned) -> 401 token_invalid', rNone.status === 401 && rNone.json.error === 'token_invalid', rNone.json);
      const invalidHdr = rNone.headers.get('www-authenticate') ?? '';
      check('invalid token challenge has error="invalid_token"', invalidHdr.startsWith('Bearer realm="pulsetick", error="invalid_token"'), invalidHdr);

      const expired = await call(await makeToken('a', { iatOffsetSec: -1000, ttlSec: 900 }));
      check('expired (beyond 30s tolerance) -> 401 token_expired', expired.status === 401 && expired.json.error === 'token_expired', expired.json);
      const skewed = await call(await makeToken(`${RUN}skew`, { iatOffsetSec: -915, ttlSec: 900 }));
      check('expired 15s ago (within 30s tolerance) -> accepted', skewed.status !== 401, skewed.json);
      const audArray = await http('POST', '/queue/join', { concertId: A }, await makeToken(`${RUN}arr`, { aud: ['other', 'pulsetick'] }));
      check('aud as array containing "pulsetick" -> accepted', audArray.status === 200, audArray.json);

      // Impersonation attempts: userId in body / query must be ignored, sub wins.
      const victim = `${RUN}victim`;
      const attacker = `${RUN}attacker`;
      await join(A, attacker);
      const spoofJoin = await http('POST', '/queue/join', { concertId: A, userId: victim }, await tokenOf(attacker));
      check('join with body userId: still the token user', spoofJoin.status === 200 && (await redis.zscore(`queue:{${A}}:active`, victim)) === null, spoofJoin.json);
      const spoofRes = await http('POST', '/reserve', { concertId: A, seatIds: ['T2'], userId: victim }, await tokenOf(attacker));
      check('reserve with body userId: seat owned by the token user', spoofRes.status === 201 && (await redis.get(`seat:{${A}}:T2`)) === attacker, [spoofRes.status, await redis.get(`seat:{${A}}:T2`)]);
      const spoofStatus = await http('GET', `/queue-status?concertId=${A}&userId=${victim}`, undefined, await tokenOf(attacker));
      check('queue-status with ?userId=: answers for the token user', spoofStatus.json.status === 'admitted', spoofStatus.json);
      await waitFor(() => eventsOf('SeatReserved', A).length >= 1, 3000);
      check('SeatReserved.userId = token sub', eventsOf('SeatReserved', A).some((e) => e.body.seatId === 'T2' && e.body.userId === attacker));

      // Cached token path (second request with the same token) must give the same answer.
      const again = await status(A, attacker);
      check('repeated request with same token (verification cache) -> same result', again.json.status === 'admitted', again.json);
    }

    // ---------------------------------------------------------------- per-user holds index
    console.log('\n[9] holds:{c}:{u} index: expiry claim, stale entries, release, GET /holds isolation');
    {
      const H = `${RUN}holds`;
      const shortLocks = new SeatLockService(redis, { ttlSec: 1, graceSec: 0 });
      const longLocks = new SeatLockService(redis, { ttlSec: 30, graceSec: 0 });
      const hk = (u: string) => `holds:{${H}}:${u}`;

      // h1: E1 lapses after 1s; E2 (30s) keeps h1's key alive, so only the claim script
      // can remove E1 from it (the key TTL would hide a missing ZREM otherwise).
      await shortLocks.lockSeats(H, ['E1'], 'h1');
      await longLocks.lockSeats(H, ['E2'], 'h1');
      check('lock adds seats to holds:{c}:{u}', (await redis.zscore(hk('h1'), 'E1')) !== null && (await redis.zscore(hk('h1'), 'E2')) !== null);
      check('key TTL follows the latest hold (~30s)', (await redis.pttl(hk('h1'))) > 25_000, await redis.pttl(hk('h1')));
      await shortLocks.lockSeats(H, ['E9'], 'h1');
      check('a shorter later hold never shortens the key TTL', (await redis.pttl(hk('h1'))) > 25_000, await redis.pttl(hk('h1')));

      // h2: E3 lapses and is re-locked by h3 -> "taken by someone else" branch; E4 keeps h2's key alive.
      await shortLocks.lockSeats(H, ['E3'], 'h2');
      await longLocks.lockSeats(H, ['E4'], 'h2');

      await sleep(1300); // E1, E3, E9 locks expired in Redis
      check('h3 re-locks lapsed E3', (await longLocks.lockSeats(H, ['E3'], 'h3')).ok);

      const claimed = await longLocks.claimExpired(H, Date.now(), 100);
      check('sweeper claim takes lapsed E1, E9 (lock gone)', claimed.map((c) => c.seatId).sort().join() === 'E1,E9', claimed);
      check('expiry claim removed E1, E9 from holds:{c}:h1, E2 kept', (await redis.zrange(hk('h1'), 0, -1)).join() === 'E2', await redis.zrange(hk('h1'), 0, -1));
      check('seat re-locked by another user: E3 removed from holds:{c}:h2, E4 kept', (await redis.zrange(hk('h2'), 0, -1)).join() === 'E4', await redis.zrange(hk('h2'), 0, -1));
      check('h3 holds E3 in its own key', (await redis.zscore(hk('h3'), 'E3')) !== null);

      // Stale entries the scripts could not see (e.g. a lock lost to an outage): GET /holds
      // must not list them and must drop them from the key.
      const future = Date.now() + 60_000;
      await redis.zadd(hk('h1'), future, 'Z1', future, 'Z2');
      await redis.set(`seat:{${H}}:Z1`, 'someone-else', 'EX', 60); // Z1 owned by another user; Z2 has no lock
      const h1 = await holdsOf(H, 'h1');
      check('GET /holds h1 -> E2 only (stale Z1, Z2 dropped)', (await heldSeats(H, 'h1')) === 'E2', h1.json);
      check('stale entries removed from the key', (await redis.zscore(hk('h1'), 'Z1')) === null && (await redis.zscore(hk('h1'), 'Z2')) === null);

      // Isolation: each user sees only their own holds; a ?userId= is ignored.
      check('GET /holds h3 -> E3 only', (await heldSeats(H, 'h3')) === 'E3');
      const spoof = await http('GET', `/holds?concertId=${H}&userId=h1`, undefined, await tokenOf('h3'));
      check('GET /holds ?userId=h1 with h3 token -> still h3 holds', spoof.json.seats.map((s: { seatId: string }) => s.seatId).join() === 'E3', spoof.json);
      check('GET /holds without token -> 401', (await http('GET', `/holds?concertId=${H}`)).status === 401);
      check('GET /holds for a user with no holds -> empty list', (await holdsOf(H, 'nobody')).json.seats.length === 0);

      // Owner release removes the entry; a non-owner release changes nothing.
      await longLocks.releaseSeats(H, ['E2'], 'h3');
      check('non-owner release keeps E2 in holds:{c}:h1', (await redis.zscore(hk('h1'), 'E2')) !== null);
      await longLocks.releaseSeats(H, ['E2'], 'h1');
      check('owner release removes E2 from holds:{c}:h1', (await redis.zscore(hk('h1'), 'E2')) === null);
      check('GET /holds h1 after release -> empty', (await heldSeats(H, 'h1')) === '');
      await longLocks.releaseSeats(H, ['E3'], 'h3');
      await longLocks.releaseSeats(H, ['E4'], 'h2');
      check('all holds of the concert released -> per-user keys empty', (await redis.zcard(hk('h2'))) + (await redis.zcard(hk('h3'))) === 0);
    }

    // ---------------------------------------------------------------- compensation (cancel)
    console.log('\n[6] Publish failure -> locks released + SeatReleased { reason: "cancelled" }');
    {
      // A second instance whose confirm timeout (1 ms) is shorter than any real broker
      // round trip: every SeatReserved "fails" although the broker actually got it —
      // exactly the ambiguous case the cancel path is designed for.
      await stopServer(server);
      server2 = startServer({ ...SERVER_ENV, PUBLISH_CONFIRM_TIMEOUT_MS: '1' });
      const up2 = await waitFor(async () => (await http('GET', '/health').catch(() => ({ status: 0 }))).status === 200, 20_000);
      check('second instance (confirm timeout 1ms) up', up2);
      const K = `${RUN}cancel`;
      await join(K, 'k');
      const r = await reserve(K, 'k', ['K1', 'K2']);
      check('/reserve -> 503', r.status === 503, r);
      check('locks released immediately', (await redis.exists(`seat:{${K}}:K1`, `seat:{${K}}:K2`)) === 0);
      check('cancelled seats removed from holds:{c}:{u}', (await redis.zcard(`holds:{${K}}:k`)) === 0);
      check('quota refunded', ['0', null].includes(await redis.get(`queue:{${K}}:quota:k`)));
      // The cancel publish also "times out" (1 ms) but reaches the broker; the hold is
      // additionally handed to the sweeper, which announces it as expired.
      const got = await waitFor(() => eventsOf('SeatReleased', K).length >= 2, 5000);
      const rel = eventsOf('SeatReleased', K);
      check('SeatReleased published for both seats', got && new Set(rel.map((e) => e.body.seatId)).size === 2, rel.map((e) => [e.body.seatId, e.body.reason]));
      check('SeatReleased order: never before its SeatReserved', rel.every((rl) => {
        const idxRel = events.indexOf(rl);
        const idxRes = events.findIndex((e) => e.routingKey === 'SeatReserved' && e.body.concertId === K && e.body.seatId === rl.body.seatId);
        return idxRes === -1 || idxRes < idxRel;
      }));
      check('seat bookable again right away', (await reserve(K, 'k', ['K1'])).status !== 409);
    }

    // ---------------------------------------------------------------- contract
    console.log('\n[8] Contract: everything booking-node published vs docs/api-contracts/events.json');
    checkAllPublishedEvents();
  } finally {
    // Servers first: a live instance would re-declare the per-run topology on reconnect.
    await stopServer(server);
    await stopServer(server2);
    await conn?.close().catch(() => undefined); // also drops the exclusive tap queue
    await cleanupRedis(redis).catch((err: unknown) => console.error('Redis cleanup failed:', err));
    await cleanupRabbit().catch((err: unknown) => console.error('RabbitMQ cleanup failed:', err));
    redis.disconnect();
  }

  console.log(`\n${passed} passed, ${failures.length} failed`);
  if (failures.length) {
    console.log('Failed:\n  - ' + failures.join('\n  - '));
    process.exitCode = 1;
  }
}

/** Remove this run's Redis data; leave other data alone. */
async function cleanupRedis(redis: Redis): Promise<void> {
  let cursor = '0';
  do {
    const [next, keys] = await redis.scan(cursor, 'MATCH', `*${RUN}*`, 'COUNT', 1000);
    cursor = next;
    if (keys.length) await redis.del(...keys);
  } while (cursor !== '0');
  // Work lists live outside the concert slots.
  for (const set of ['queue:concerts', 'seat-holds:concerts']) {
    const mine = (await redis.smembers(set)).filter((c) => c.startsWith(RUN));
    if (mine.length) await redis.srem(set, ...mine);
  }
}

/**
 * Delete the per-run RabbitMQ topology. Uses its own connection (the test's may be dead
 * after a failure) and one channel per object: deleting something this run never got to
 * declare is a 404 that closes only that channel.
 */
async function cleanupRabbit(): Promise<void> {
  const conn = await amqp.connect(RABBITMQ_URL);
  conn.on('error', () => undefined);
  const removed: string[] = [];
  const attempt = async (what: string, op: (c: Channel) => Promise<unknown>): Promise<void> => {
    const c = await conn.createChannel();
    c.on('error', () => undefined);
    try {
      await op(c);
      removed.push(what);
      await c.close();
    } catch {
      /* not declared in this run */
    }
  };
  try {
    // Queues first: deleting a queue drops its bindings to the exchanges.
    await attempt(`queue ${ORDER_PAID_QUEUE}`, (c) => c.deleteQueue(ORDER_PAID_QUEUE));
    await attempt(`queue ${ORDER_PAID_DLQ}`, (c) => c.deleteQueue(ORDER_PAID_DLQ));
    await attempt(`exchange ${EXCHANGE}`, (c) => c.deleteExchange(EXCHANGE));
    await attempt(`exchange ${DLX}`, (c) => c.deleteExchange(DLX));
  } finally {
    await conn.close().catch(() => undefined);
  }
  console.log(`\ncleanup: Redis keys of ${RUN} deleted; RabbitMQ deleted: ${removed.join(', ') || 'nothing'}`);
}

main().catch((err) => {
  console.error(err);
  process.exitCode = 1;
});
