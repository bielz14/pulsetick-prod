// RabbitMQ consumer: decisions of core-symfony -> Redis
import amqp, { type Channel, type ChannelModel, type ConsumeMessage } from 'amqplib';
import type { FastifyBaseLogger } from 'fastify';
import {
  EventName,
  type OrderPaidEvent,
  type SalesClosedEvent,
  type SalesOpenedEvent,
  type SeatReleaseReason,
  type SeatReleasedEvent,
} from '../contracts/events.js';
import { ID_PATTERN } from '../routes/validation.js';
import type { SeatLockService } from '../services/redisLock.js';

export interface CoreEventsConsumerOptions {
  url: string;
  exchange: string;
  queue: string;
  deadLetterExchange: string;
  prefetch: number;
  dedupTtlSec: number;
  /** Hold length (SEAT_LOCK_TTL_SEC): bounds which hold a cancel can be about. */
  seatLockTtlSec: number;
  locks: SeatLockService;
  logger: FastifyBaseLogger;
}

/** Delay before a delivery that failed on Redis is requeued (avoids a hot requeue loop). */
const REQUEUE_DELAY_MS = 1000;
/** Same slack as core's SeatReleaseRecorder: PostgreSQL stores holds in whole seconds. */
const ROUNDING_SLACK_MS = 1000;

/**
 * Applies core-symfony's decisions (PostgreSQL is the arbiter) to Redis:
 *   OrderPaid     seats sold: lock becomes permanent, hold leaves the index;
 *   SeatReleased  hold ended (expired / cancelled / payment_failed): lock dropped —
 *                 only the hold the event is about (owner + expiry bound), never a
 *                 newer hold of the same user;
 *   SalesOpened   concert goes on sale: seats sold before it (soldSeatIds) become
 *                 permanent locks, so nobody can hold them;
 *   SalesClosed   concert stops selling: all its seat keys deleted, new holds refused.
 * SeatReleased events booking-node published itself come back here too and are
 * no-ops (their lock is already gone).
 *
 * Idempotent: every script deduplicates by eventId. Ack only after Redis applied
 * it; malformed messages are dead-lettered.
 *
 * Topology (idempotent declarations):
 *   exchange  pulsetick.events          topic, durable   (shared)
 *   queue     booking.order-paid        durable, DLX -> pulsetick.events.dlx,
 *                                       bound to OrderPaid, SeatReleased, SalesOpened, SalesClosed
 *                                       (historic name kept: renaming would orphan the
 *                                       existing queue, which would then fill up forever)
 *   exchange  pulsetick.events.dlx      direct, durable  (shared with realtime-node)
 *   queue     booking.order-paid.dlq    durable
 */
export class CoreEventsConsumer {
  private connection: ChannelModel | null = null;
  private channel: Channel | null = null;
  private consumerTag: string | null = null;
  private connecting: Promise<void> | null = null;
  private reconnectTimer: NodeJS.Timeout | null = null;
  private reconnectAttempt = 0;
  private closed = false;
  private readonly inFlight = new Set<Promise<void>>();

  constructor(private readonly opts: CoreEventsConsumerOptions) {}

  get isReady(): boolean {
    return this.channel !== null;
  }

  /** Connects in the background; these events are not on the booking hot path. */
  start(): void {
    this.connect().catch((err: unknown) => {
      this.opts.logger.error({ err }, 'Core events consumer failed to connect');
      this.scheduleReconnect();
    });
  }

  async close(): Promise<void> {
    this.closed = true;
    if (this.reconnectTimer) clearTimeout(this.reconnectTimer);
    const { channel, consumerTag } = this;
    if (channel && consumerTag) await channel.cancel(consumerTag).catch(() => undefined);
    await Promise.allSettled([...this.inFlight]);
    const conn = this.connection;
    this.channel = null;
    this.connection = null;
    // Unacked deliveries go back to the queue.
    if (conn) await conn.close().catch(() => undefined);
  }

  private connect(): Promise<void> {
    if (this.connecting) return this.connecting;
    this.connecting = (async () => {
      const { logger: log, exchange, queue, deadLetterExchange, prefetch } = this.opts;
      const conn = await amqp.connect(this.opts.url);
      try {
        const channel = await conn.createChannel();
        await channel.prefetch(prefetch);

        await channel.assertExchange(exchange, 'topic', { durable: true });
        await channel.assertExchange(deadLetterExchange, 'direct', { durable: true });
        const dlq = `${queue}.dlq`;
        await channel.assertQueue(dlq, { durable: true });
        await channel.bindQueue(dlq, deadLetterExchange, queue);
        await channel.assertQueue(queue, {
          durable: true,
          arguments: {
            'x-dead-letter-exchange': deadLetterExchange,
            'x-dead-letter-routing-key': queue,
          },
        });
        for (const key of [EventName.OrderPaid, EventName.SeatReleased, EventName.SalesOpened, EventName.SalesClosed]) {
          await channel.bindQueue(queue, exchange, key);
        }

        conn.on('error', (err: Error) => log.error({ err }, 'RabbitMQ consumer connection error'));
        conn.on('close', () => this.onConnectionLost('connection closed'));
        channel.on('error', (err: Error) => log.error({ err }, 'RabbitMQ consumer channel error'));
        channel.on('close', () => {
          if (this.channel === channel) this.onConnectionLost('channel closed');
        });

        this.connection = conn;
        this.channel = channel;
        const { consumerTag } = await channel.consume(queue, (msg) => this.onMessage(channel, msg), { noAck: false });
        this.consumerTag = consumerTag;
        this.reconnectAttempt = 0;
        log.info({ queue }, 'Core events consumer ready');
      } catch (err) {
        this.channel = null;
        this.connection = null;
        await conn.close().catch(() => undefined);
        throw err;
      }
    })().finally(() => {
      this.connecting = null;
    });
    return this.connecting;
  }

  private onMessage(channel: Channel, msg: ConsumeMessage | null): void {
    if (!msg) {
      this.onConnectionLost('consumer cancelled by broker');
      return;
    }
    const task = this.handle(channel, msg).finally(() => this.inFlight.delete(task));
    this.inFlight.add(task);
  }

  private async handle(channel: Channel, msg: ConsumeMessage): Promise<void> {
    const log = this.opts.logger;
    const name = msg.fields.routingKey || msg.properties.type;
    const event = parseCoreEvent(name, msg.content);
    if (!event) {
      log.warn({ routingKey: name, messageId: msg.properties.messageId }, 'Malformed core event, dead-lettering');
      settle(() => channel.nack(msg, false, false));
      return;
    }

    try {
      await this.apply(event);
      settle(() => channel.ack(msg));
    } catch (err) {
      log.error({ err, event: event.name, eventId: event.payload.eventId }, 'Core event not applied, requeueing');
      await new Promise((r) => setTimeout(r, REQUEUE_DELAY_MS));
      settle(() => channel.nack(msg, false, true));
    }
  }

  private async apply(event: CoreEvent): Promise<void> {
    const { locks, logger: log, dedupTtlSec } = this.opts;
    switch (event.name) {
      case EventName.OrderPaid: {
        const e = event.payload;
        const applied = await locks.markSold(e.eventId, e.orderId, e.concertId, e.seatIds, e.userId, dedupTtlSec);
        log.info(
          { eventId: e.eventId, orderId: e.orderId, seats: e.seatIds.length, duplicate: !applied },
          'OrderPaid applied: seats sold',
        );
        return;
      }
      case EventName.SeatReleased: {
        const e = event.payload;
        const outcome = await locks.releaseHold(
          e.eventId,
          e.concertId,
          e.seatId,
          e.userId,
          maxHoldExpiryMs(e.reason, Date.parse(e.releasedAt), this.opts.seatLockTtlSec),
          dedupTtlSec,
        );
        log.debug({ eventId: e.eventId, seatId: e.seatId, reason: e.reason, outcome }, 'SeatReleased applied');
        return;
      }
      case EventName.SalesOpened: {
        const e = event.payload;
        const result = await locks.markPreSold(e.eventId, e.concertId, e.soldSeatIds, dedupTtlSec);
        log.info(
          { eventId: e.eventId, concertId: e.concertId, soldSeats: e.soldSeatIds.length, result: result ?? 'duplicate' },
          'SalesOpened applied: pre-sold seats locked',
        );
        return;
      }
      case EventName.SalesClosed: {
        const e = event.payload;
        const deleted = await locks.closeConcert(e.concertId);
        log.info({ eventId: e.eventId, concertId: e.concertId, deletedSeatKeys: deleted }, 'SalesClosed applied');
        return;
      }
    }
  }

  private onConnectionLost(reason: string): void {
    const conn = this.connection;
    this.channel = null;
    this.connection = null;
    this.consumerTag = null;
    if (this.closed) return;
    this.opts.logger.warn({ reason }, 'Core events consumer lost connection, reconnecting');
    conn?.close().catch(() => undefined);
    this.scheduleReconnect();
  }

  private scheduleReconnect(): void {
    if (this.closed || this.reconnectTimer) return;
    const delay = Math.min(30_000, 500 * 2 ** this.reconnectAttempt++);
    this.reconnectTimer = setTimeout(() => {
      this.reconnectTimer = null;
      this.connect().catch((err: unknown) => {
        this.opts.logger.error({ err, delay }, 'Core events consumer reconnect failed');
        this.scheduleReconnect();
      });
    }, delay);
    this.reconnectTimer.unref();
  }
}

/** ack/nack on a closed channel throws; the broker redelivers those messages anyway. */
function settle(fn: () => void): void {
  try {
    fn();
  } catch {
    /* channel already closed */
  }
}

const UUID_RE = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
// Ids that become parts of Redis keys / index members must satisfy the same rule as /reserve.
const ID_RE = new RegExp(ID_PATTERN);
const isId = (v: unknown): v is string => typeof v === 'string' && ID_RE.test(v);
// events.json "iso8601 with offset".
const ISO8601_OFFSET_RE = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/;
const isInstant = (v: unknown): v is string =>
  typeof v === 'string' && ISO8601_OFFSET_RE.test(v) && !Number.isNaN(Date.parse(v));
const REASONS: readonly string[] = ['expired', 'cancelled', 'payment_failed'] satisfies SeatReleaseReason[];

export type CoreEvent =
  | { name: typeof EventName.OrderPaid; payload: OrderPaidEvent }
  | { name: typeof EventName.SeatReleased; payload: SeatReleasedEvent }
  | { name: typeof EventName.SalesOpened; payload: SalesOpenedEvent }
  | { name: typeof EventName.SalesClosed; payload: SalesClosedEvent };

/**
 * Latest expiry the released hold can have (same rule as core's SeatReleaseRecorder):
 * expired -> releasedAt IS the hold's expiry; cancelled / payment_failed -> the hold
 * was alive at releasedAt and began before it, so it ends by releasedAt + hold TTL.
 */
export function maxHoldExpiryMs(reason: SeatReleaseReason, releasedAtMs: number, seatLockTtlSec: number): number {
  return releasedAtMs + ROUNDING_SLACK_MS + (reason === 'expired' ? 0 : seatLockTtlSec * 1000);
}

/** Validates against docs/api-contracts/events.json; the routing key selects the schema. */
export function parseCoreEvent(name: string | undefined, content: Buffer): CoreEvent | null {
  let p: Record<string, unknown>;
  try {
    const parsed: unknown = JSON.parse(content.toString('utf8'));
    if (typeof parsed !== 'object' || parsed === null || Array.isArray(parsed)) return null;
    p = parsed as Record<string, unknown>;
  } catch {
    return null;
  }
  if (typeof p.eventId !== 'string' || !UUID_RE.test(p.eventId) || !isId(p.concertId)) return null;

  switch (name) {
    case EventName.OrderPaid:
      if (typeof p.orderId !== 'string' || p.orderId.length === 0 || !isId(p.userId)) return null;
      if (!Array.isArray(p.seatIds) || p.seatIds.length === 0 || !p.seatIds.every(isId)) return null;
      return {
        name,
        payload: { eventId: p.eventId, orderId: p.orderId, concertId: p.concertId, seatIds: p.seatIds, userId: p.userId },
      };
    case EventName.SeatReleased:
      if (!isId(p.seatId) || !isId(p.userId) || !isInstant(p.releasedAt)) return null;
      if (typeof p.reason !== 'string' || !REASONS.includes(p.reason)) return null;
      return {
        name,
        payload: {
          eventId: p.eventId,
          concertId: p.concertId,
          seatId: p.seatId,
          userId: p.userId,
          reason: p.reason as SeatReleaseReason,
          releasedAt: p.releasedAt,
        },
      };
    case EventName.SalesOpened:
      // Empty list is valid: nothing was sold before the sale.
      if (!Array.isArray(p.soldSeatIds) || !p.soldSeatIds.every(isId) || !isInstant(p.openedAt)) return null;
      return {
        name,
        payload: { eventId: p.eventId, concertId: p.concertId, soldSeatIds: p.soldSeatIds, openedAt: p.openedAt },
      };
    case EventName.SalesClosed:
      if (!isInstant(p.closedAt)) return null;
      return { name, payload: { eventId: p.eventId, concertId: p.concertId, closedAt: p.closedAt } };
    default:
      return null;
  }
}
