// RabbitMQ ConfirmChannel publisher
import amqp, { type ChannelModel, type ConfirmChannel } from 'amqplib';
import type { FastifyBaseLogger } from 'fastify';
import { CONTRACT_FIELDS, type EventName, type EventPayloads } from '../contracts/events.js';

export class ContractViolationError extends Error {
  constructor(event: EventName, missing: string[]) {
    super(`${event} payload is missing contract fields: ${missing.join(', ')}`);
    this.name = 'ContractViolationError';
  }
}

/**
 * Serializes exactly the fields declared in events.json, in contract order:
 * extra properties (e.g. from an object spread) never leak onto the wire, and a
 * missing field fails loudly instead of being silently dropped by JSON.stringify.
 */
export function serializeEvent<E extends EventName>(name: E, payload: EventPayloads[E]): Buffer {
  const fields = CONTRACT_FIELDS[name];
  const record = payload as unknown as Record<string, unknown>;
  const missing = fields.filter((f) => record[f] === undefined || record[f] === null);
  if (missing.length > 0) throw new ContractViolationError(name, missing);
  // A replacer array whitelists property names; contract payloads are flat, and
  // array elements (OrderPaid.seatIds) are not filtered by it.
  return Buffer.from(JSON.stringify(payload, fields as string[]));
}

export class PublisherUnavailableError extends Error {
  constructor(message = 'RabbitMQ publisher is not connected') {
    super(message);
    this.name = 'PublisherUnavailableError';
  }
}

export interface PublisherOptions {
  url: string;
  exchange: string;
  confirmTimeoutMs: number;
  logger: FastifyBaseLogger;
}

/**
 * Publishes contract events (docs/api-contracts/events.json) to a durable topic
 * exchange through a ConfirmChannel. publish() resolves only after the broker
 * has acked the message (persistent: true => it is on disk for durable queues).
 *
 * Message layout:
 *   exchange    = options.exchange (topic, durable)
 *   routing key = event name, e.g. "SeatReserved"
 *   body        = JSON payload exactly as in events.json
 *   messageId   = payload.eventId  (consumers deduplicate by it)
 *   type        = event name
 */
export class EventPublisher {
  private connection: ChannelModel | null = null;
  private channel: ConfirmChannel | null = null;
  private connecting: Promise<void> | null = null;
  private reconnectTimer: NodeJS.Timeout | null = null;
  private reconnectAttempt = 0;
  private closed = false;

  constructor(private readonly opts: PublisherOptions) {}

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

  async publish<E extends EventName>(name: E, payload: EventPayloads[E]): Promise<void> {
    // Validate before the connection check: a contract bug is not an outage.
    const body = serializeEvent(name, payload);

    const channel = this.channel;
    if (!channel) throw new PublisherUnavailableError();

    await new Promise<void>((resolve, reject) => {
      const timer = setTimeout(
        () => reject(new PublisherUnavailableError(`No broker confirm within ${this.opts.confirmTimeoutMs}ms`)),
        this.opts.confirmTimeoutMs,
      );
      try {
        // The return value only signals write-buffer backpressure; the message is
        // still queued and the confirm callback fires either way.
        channel.publish(
          this.opts.exchange,
          name,
          body,
          {
            persistent: true,
            contentType: 'application/json',
            contentEncoding: 'utf-8',
            messageId: payload.eventId,
            type: name,
            timestamp: Math.floor(Date.now() / 1000),
            appId: 'booking-node',
          },
          (err) => {
            clearTimeout(timer);
            if (err) reject(err instanceof Error ? err : new Error(String(err)));
            else resolve();
          },
        );
      } catch (err) {
        // Thrown synchronously when the channel is already closing.
        clearTimeout(timer);
        reject(new PublisherUnavailableError((err as Error).message));
      }
    });
  }

  async close(): Promise<void> {
    this.closed = true;
    if (this.reconnectTimer) clearTimeout(this.reconnectTimer);
    const conn = this.connection;
    this.channel = null;
    this.connection = null;
    if (conn) {
      try {
        await conn.close(); // waits for outstanding confirms to settle
      } catch {
        /* already closed */
      }
    }
  }

  private connect(): Promise<void> {
    if (this.connecting) return this.connecting;
    this.connecting = (async () => {
      const log = this.opts.logger;
      const conn = await amqp.connect(this.opts.url);
      try {
        const channel = await conn.createConfirmChannel();
        await channel.assertExchange(this.opts.exchange, 'topic', { durable: true });

        conn.on('error', (err: Error) => log.error({ err }, 'RabbitMQ connection error'));
        conn.on('close', () => this.onConnectionLost('connection closed'));
        channel.on('error', (err: Error) => log.error({ err }, 'RabbitMQ channel error'));
        channel.on('close', () => {
          // A channel can die on its own (e.g. 404 on a deleted exchange); recycle the connection.
          if (this.channel === channel) this.onConnectionLost('channel closed');
        });

        this.connection = conn;
        this.channel = channel;
        this.reconnectAttempt = 0;
        log.info({ exchange: this.opts.exchange }, 'RabbitMQ publisher ready');
      } catch (err) {
        await conn.close().catch(() => undefined);
        throw err;
      }
    })().finally(() => {
      this.connecting = null;
    });
    return this.connecting;
  }

  private onConnectionLost(reason: string): void {
    const conn = this.connection;
    this.channel = null;
    this.connection = null;
    if (this.closed) return;
    this.opts.logger.warn({ reason }, 'RabbitMQ publisher lost connection, reconnecting');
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
