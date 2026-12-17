// RabbitMQ consumer -> Socket.io emitter
import amqp, { type Channel, type ChannelModel, type ConsumeMessage } from 'amqplib';
import { EventName } from '../contracts/events.js';
import type { SeatUpdateBatcher } from '../batching/seatUpdateBatcher.js';
import type { ContractMonitor } from './contractMonitor.js';
import { parseEvent } from './eventParser.js';
import { metrics, producerLabel } from '../metrics.js';
import type { Logger } from '../logger.js';

export interface SeatEventConsumerOptions {
  url: string;
  exchange: string;
  queue: string;
  deadLetterExchange: string;
  prefetch: number;
  batcher: SeatUpdateBatcher;
  monitor: ContractMonitor;
  logger: Logger;
}

/** Events this service reacts to — routing keys on the topic exchange (= names in events.json). */
const ROUTING_KEYS = [
  EventName.SeatReserved,
  EventName.SeatReleased,
  EventName.OrderPaid,
  EventName.SalesOpened,
  EventName.SalesClosed,
] as const;

/**
 * Consumes SeatReserved / SeatReleased / OrderPaid and hands them to the batcher.
 * Messages are NOT acked here: the batcher acks them only after the Socket.io adapter
 * emission of their batch succeeded (CLAUDE.md). Only messages that cannot yield a correct seat
 * update are dead-lettered; format-only contract violations are broadcast and reported (eventParser.ts).
 *
 * Topology (idempotent declarations):
 *   exchange  pulsetick.events            topic, durable   (shared with booking-node)
 *   queue     realtime.seat-status        durable, single-active-consumer, DLX -> pulsetick.events.dlx
 *   exchange  pulsetick.events.dlx        direct, durable
 *   queue     realtime.seat-status.dlq    durable
 *
 * Single-active-consumer: all replicas subscribe, but RabbitMQ delivers to one at a time
 * (the rest are hot standby). That keeps per-seat event order intact — two replicas
 * flushing interleaved batches could otherwise show "reserved" after "available".
 * The adapter fans each emit out to sockets on every replica anyway.
 */
export class SeatEventConsumer {
  private connection: ChannelModel | null = null;
  private channel: Channel | null = null;
  /** Separate channel for passive queue checks: a failed check closes only this one. */
  private inspectChannel: Promise<Channel> | null = null;
  private consumerTag: string | null = null;
  private connecting: Promise<void> | null = null;
  private reconnectTimer: NodeJS.Timeout | null = null;
  private reconnectAttempt = 0;
  private closed = false;

  constructor(private readonly opts: SeatEventConsumerOptions) {}

  get isReady(): boolean {
    return this.channel !== null;
  }

  /**
   * First connection, retried until RabbitMQ accepts it: after a host or Docker
   * restart the broker may still be booting (restart order is not guaranteed), and
   * failing here would leave the service down. Later failures reconnect in the background.
   */
  async start(): Promise<void> {
    for (let attempt = 0; ; attempt++) {
      try {
        await this.connect();
        return;
      } catch (err) {
        if (this.closed) throw err;
        const delay = Math.min(5_000, 500 * 2 ** attempt);
        this.opts.logger.warn({ err, attempt: attempt + 1, delay }, 'RabbitMQ not reachable yet, retrying');
        await new Promise((resolve) => setTimeout(resolve, delay));
      }
    }
  }

  /** Stop receiving new deliveries; buffered ones can still be acked until close(). */
  async stopConsuming(): Promise<void> {
    this.closed = true;
    if (this.reconnectTimer) clearTimeout(this.reconnectTimer);
    const { channel, consumerTag } = this;
    if (channel && consumerTag) await channel.cancel(consumerTag).catch(() => undefined);
    this.consumerTag = null;
  }

  get deadLetterQueue(): string {
    return `${this.opts.queue}.dlq`;
  }

  /** Messages currently in the DLQ, or null if the broker is unreachable right now. */
  async deadLetterDepth(): Promise<number | null> {
    const conn = this.connection;
    if (!conn) return null;
    try {
      this.inspectChannel ??= conn.createChannel().then((ch) => {
        const reset = (): void => {
          this.inspectChannel = null;
        };
        ch.on('close', reset);
        ch.on('error', reset);
        return ch;
      });
      const { messageCount } = await (await this.inspectChannel).checkQueue(this.deadLetterQueue);
      return messageCount;
    } catch (err) {
      this.inspectChannel = null;
      this.opts.logger.debug({ err }, 'DLQ depth check failed');
      return null;
    }
  }

  async close(): Promise<void> {
    await this.stopConsuming();
    const conn = this.connection;
    this.channel = null;
    this.connection = null;
    // Unacked deliveries are returned to the queue by the broker.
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
            'x-single-active-consumer': true,
            'x-dead-letter-exchange': deadLetterExchange,
            'x-dead-letter-routing-key': queue,
          },
        });
        for (const key of ROUTING_KEYS) await channel.bindQueue(queue, exchange, key);

        conn.on('error', (err: Error) => log.error({ err }, 'RabbitMQ connection error'));
        conn.on('close', () => this.onConnectionLost('connection closed', channel));
        channel.on('error', (err: Error) => log.error({ err }, 'RabbitMQ channel error'));
        channel.on('close', () => {
          if (this.channel === channel) this.onConnectionLost('channel closed', channel);
        });

        this.connection = conn;
        this.channel = channel;

        const { consumerTag } = await channel.consume(queue, (msg) => this.onMessage(channel, msg), {
          noAck: false,
        });
        this.consumerTag = consumerTag;
        this.reconnectAttempt = 0;
        log.info({ exchange, queue, prefetch }, 'RabbitMQ consumer ready');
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
      // Broker cancelled the consumer (e.g. queue deleted) — rebuild everything.
      this.onConnectionLost('consumer cancelled by broker', channel);
      return;
    }

    const name = msg.fields.routingKey || msg.properties.type || '';
    const producer = producerLabel(msg.properties.appId);
    metrics.eventsConsumed.inc({ event: (ROUTING_KEYS as readonly string[]).includes(name) ? name : 'other' });
    const result = parseEvent(name, msg.content);
    const sample = { messageId: msg.properties.messageId, body: msg.content.toString('utf8', 0, 512) };
    for (const v of result.violations) this.opts.monitor.violation(producer, v, sample);

    if (!result.ok) {
      this.opts.monitor.deadLettered(producer, name, result.reason, sample);
      safely(() => channel.nack(msg, false, false), this.opts.logger);
      return;
    }
    const { event } = result;

    this.opts.batcher.add({
      event,
      source: channel,
      ack: () => safely(() => channel.ack(msg), this.opts.logger),
    });
  }

  private onConnectionLost(reason: string, channel: Channel): void {
    // Deliveries of this channel can't be acked anymore; the broker redelivers them.
    this.opts.batcher.discard(channel);
    const conn = this.connection;
    this.channel = null;
    this.connection = null;
    this.consumerTag = null;
    this.inspectChannel = null;
    if (this.closed) return;
    this.opts.logger.warn({ reason }, 'RabbitMQ consumer lost connection, reconnecting');
    conn?.close().catch(() => undefined);
    this.scheduleReconnect();
  }

  private scheduleReconnect(): void {
    if (this.closed || this.reconnectTimer) return;
    const delay = Math.min(30_000, 500 * 2 ** this.reconnectAttempt++);
    this.reconnectTimer = setTimeout(() => {
      this.reconnectTimer = null;
      this.connect().catch((err: unknown) => {
        this.opts.logger.error({ err, delay }, 'RabbitMQ reconnect failed');
        this.scheduleReconnect();
      });
    }, delay);
    this.reconnectTimer.unref();
  }
}

/** ack/nack on a closed channel throws; the broker redelivers those messages anyway. */
function safely(fn: () => void, logger: Logger): void {
  try {
    fn();
  } catch (err) {
    logger.debug({ err }, 'Could not settle message on closed channel');
  }
}
