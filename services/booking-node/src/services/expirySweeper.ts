import { randomUUID } from 'node:crypto';
import type { FastifyBaseLogger } from 'fastify';
import { EventName, type SeatReleasedEvent } from '../contracts/events.js';
import type { EventPublisher } from '../rabbitmq/publisher.js';
import type { SeatLockService } from './redisLock.js';

export interface SeatExpirySweeperOptions {
  intervalMs: number;
  batchSize: number;
  /** Upper bound of back-to-back batches per concert per tick when a backlog has built up. */
  maxBatchesPerTick: number;
  /** Same as the lock grace: holds are only claimed this long after their expiry. */
  graceMs: number;
}

/**
 * SAFETY NET. core-symfony ends holds (PostgreSQL is the arbiter) and announces
 * them; booking-node then drops the lock (CoreEventsConsumer). This sweeper only
 * handles holds still indexed after expiry + grace — whose lock therefore lapsed
 * on its own TTL — i.e. holds core never recorded (SeatReserved lost or rejected)
 * or core being down for longer than the grace period. For those it publishes
 * SeatReleased { reason: "expired" } so realtime-node shows the seat free again.
 *
 * Claims are atomic per concert, so several booking-node instances never announce
 * the same hold twice. releasedAt is the hold's expiry, not the sweep time. If a
 * publish fails, the hold goes back into the index and a later sweep retries
 * (new eventId; consumers treat "seat available" idempotently).
 */
export class SeatExpirySweeper {
  private timer: NodeJS.Timeout | null = null;
  private running: Promise<void> | null = null;
  private stopped = true;

  constructor(
    private readonly locks: SeatLockService,
    private readonly publisher: EventPublisher,
    private readonly opts: SeatExpirySweeperOptions,
    private readonly log: FastifyBaseLogger,
  ) {}

  start(): void {
    if (!this.stopped) return;
    this.stopped = false;
    this.schedule();
  }

  /** Stop ticking and wait for an in-flight sweep, so its publishes settle before shutdown. */
  async stop(): Promise<void> {
    this.stopped = true;
    if (this.timer) clearTimeout(this.timer);
    this.timer = null;
    await this.running;
  }

  /** One tick: drain due holds in batches. Returns the number of holds announced. */
  async sweep(nowMs = Date.now()): Promise<number> {
    let announced = 0;
    for (const concertId of await this.locks.concertsWithHolds()) {
      announced += await this.sweepConcert(concertId, nowMs - this.opts.graceMs);
    }
    if (announced > 0) this.log.warn({ announced }, 'Lapsed holds announced by the safety net (core did not end them)');
    return announced;
  }

  private async sweepConcert(concertId: string, dueMs: number): Promise<number> {
    let announced = 0;
    for (let i = 0; i < this.opts.maxBatchesPerTick; i++) {
      // Claiming without a broker would only bounce holds back into the index.
      if (!this.publisher.isReady) break;

      const holds = await this.locks.claimExpired(concertId, dueMs, this.opts.batchSize);
      if (holds.length === 0) break;

      const results = await Promise.allSettled(
        holds.map((hold) => {
          const event: SeatReleasedEvent = {
            eventId: randomUUID(),
            concertId: hold.concertId,
            seatId: hold.seatId,
            userId: hold.userId,
            reason: 'expired',
            releasedAt: hold.expiredAt.toISOString(),
          };
          return this.publisher.publish(EventName.SeatReleased, event);
        }),
      );

      const failed = holds.filter((_, idx) => results[idx]!.status === 'rejected');
      announced += holds.length - failed.length;
      if (failed.length > 0) {
        const reason = (results.find((r) => r.status === 'rejected') as PromiseRejectedResult).reason;
        this.log.warn({ err: reason, failed: failed.length }, 'SeatReleased publish failed, holds returned to the index');
        await Promise.all(failed.map((hold) => this.locks.restoreExpired(hold)));
        break;
      }
      if (holds.length < this.opts.batchSize) break;
    }
    return announced;
  }

  private schedule(): void {
    if (this.stopped) return;
    this.timer = setTimeout(() => {
      this.running = this.sweep()
        .then(() => undefined)
        .catch((err: unknown) => this.log.error({ err }, 'Seat expiry sweep failed'))
        .finally(() => {
          this.running = null;
          this.schedule();
        });
    }, this.opts.intervalMs);
    this.timer.unref();
  }
}
