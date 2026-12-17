import { randomUUID } from 'node:crypto';
import type { FastifyBaseLogger, FastifyInstance, onRequestAsyncHookHandler } from 'fastify';
import { EventName, type SeatReleasedEvent, type SeatReservedEvent } from '../contracts/events.js';
import type { EventPublisher } from '../rabbitmq/publisher.js';
import type { QueueManager } from '../services/queueManager.js';
import type { SeatLockService } from '../services/redisLock.js';
import { ID_PATTERN } from './validation.js';

interface ReserveBody {
  concertId: string;
  seatIds: string[];
}

export interface ReserveRouteDeps {
  locks: SeatLockService;
  publisher: EventPublisher;
  queue: QueueManager;
  maxSeats: number;
  /** Verifies the Bearer token and sets request.userId (docs/api-contracts/auth.md). */
  auth: onRequestAsyncHookHandler;
}

export async function reserveRoutes(app: FastifyInstance, deps: ReserveRouteDeps): Promise<void> {
  const { locks, publisher, queue, maxSeats, auth } = deps;

  app.post<{ Body: ReserveBody }>(
    '/reserve',
    {
      onRequest: auth,
      schema: {
        // userId is NOT accepted from the client: it comes from the token's `sub` only
        // (a stray userId property is stripped by Fastify's default Ajv setup).
        body: {
          type: 'object',
          required: ['concertId', 'seatIds'],
          additionalProperties: false,
          properties: {
            concertId: { type: 'string', pattern: ID_PATTERN },
            seatIds: {
              type: 'array',
              minItems: 1,
              maxItems: maxSeats,
              uniqueItems: true,
              items: { type: 'string', pattern: ID_PATTERN },
            },
          },
        },
        // Response schemas let Fastify use the precompiled fast-json-stringify serializer.
        response: {
          201: {
            type: 'object',
            properties: {
              concertId: { type: 'string' },
              seatIds: { type: 'array', items: { type: 'string' } },
              expiresAt: { type: 'string' },
            },
          },
          403: {
            type: 'object',
            properties: { error: { type: 'string' } },
          },
          409: {
            type: 'object',
            properties: {
              error: { type: 'string' },
              takenSeatIds: { type: 'array', items: { type: 'string' } },
            },
          },
          // SalesClosed received for this concert (started / closed / cancelled).
          410: {
            type: 'object',
            properties: { error: { type: 'string' } },
          },
          503: {
            type: 'object',
            properties: { error: { type: 'string' } },
          },
        },
      },
    },
    async (request, reply) => {
      const { concertId, seatIds } = request.body;
      const userId = request.userId;

      // Fail fast before touching Redis: a lock we cannot announce is useless.
      if (!publisher.isReady) {
        return reply.code(503).send({ error: 'Booking temporarily unavailable' });
      }

      // Only users let through the waiting room may lock seats, and only up to
      // the per-admission limit (checked and reserved atomically).
      const quota = await queue.takeSeatQuota(concertId, userId, seatIds.length);
      if (!quota.ok) {
        return reply.code(403).send({
          error:
            quota.reason === 'not_admitted'
              ? 'Not admitted from the waiting queue'
              : 'Seat limit per admission reached',
        });
      }
      const refundQuota = (): Promise<void> =>
        queue.refundSeatQuota(concertId, userId, seatIds.length).catch((err: unknown) => {
          request.log.error({ err, concertId, userId }, 'Failed to refund seat quota');
        });

      let lock: Awaited<ReturnType<SeatLockService['lockSeats']>>;
      try {
        lock = await locks.lockSeats(concertId, seatIds, userId);
      } catch (err) {
        await refundQuota();
        throw err;
      }
      if (!lock.ok) {
        await refundQuota();
        if (lock.reason === 'sales_closed') {
          return reply.code(410).send({ error: 'Sales for this concert are closed' });
        }
        return reply.code(409).send({ error: 'Seats already taken', takenSeatIds: lock.takenSeatIds });
      }

      const expiresAt = lock.expiresAt.toISOString();
      const events: SeatReservedEvent[] = seatIds.map((seatId) => ({
        eventId: randomUUID(),
        concertId,
        seatId,
        userId,
        expiresAt,
      }));

      const results = await Promise.allSettled(
        events.map((event) => publisher.publish(EventName.SeatReserved, event)),
      );
      const failure = results.find((r): r is PromiseRejectedResult => r.status === 'rejected');
      if (failure) {
        // Compensate: a partially announced reservation is cancelled as a whole.
        request.log.error({ err: failure.reason, concertId, seatIds }, 'SeatReserved publish failed, cancelling');
        await cancelReservation(request.log, locks, publisher, concertId, seatIds, userId);
        await refundQuota();
        return reply.code(503).send({ error: 'Booking temporarily unavailable' });
      }

      return reply.code(201).send({ concertId, seatIds, expiresAt });
    },
  );
}

/**
 * Undo a reservation whose SeatReserved events were not all confirmed.
 *
 * 1. Release the locks (owner-checked), so the seats are bookable again at once.
 * 2. Announce SeatReleased { reason: "cancelled" } for EVERY seat, not only the
 *    confirmed ones: a publish that timed out may still have reached the broker.
 *    Same channel => the broker keeps order, so the release never overtakes its
 *    SeatReserved. A release for a never-announced seat is harmless to consumers.
 * 3. Seats whose cancel could not be published (typically: broker down) go back
 *    into the holds index; SeatExpirySweeper announces them (as "expired") once
 *    the grace period has passed and the broker is back. Meanwhile core-symfony
 *    still counts a hold it recorded and ends it itself at its expiry (with its
 *    own SeatReleased). If the seat is re-locked by someone else, the sweeper
 *    drops the entry: the new SeatReserved supersedes it.
 */
async function cancelReservation(
  log: FastifyBaseLogger,
  locks: SeatLockService,
  publisher: EventPublisher,
  concertId: string,
  seatIds: readonly string[],
  userId: string,
): Promise<void> {
  try {
    await locks.releaseSeats(concertId, seatIds, userId);
  } catch (err) {
    // Locks stay until their TTL; the sweeper then announces them as "expired".
    log.error({ err, concertId, seatIds }, 'Failed to release seat locks');
    return;
  }

  const releasedAt = new Date();
  const results = await Promise.allSettled(
    seatIds.map((seatId) => {
      const event: SeatReleasedEvent = {
        eventId: randomUUID(),
        concertId,
        seatId,
        userId,
        reason: 'cancelled',
        releasedAt: releasedAt.toISOString(),
      };
      return publisher.publish(EventName.SeatReleased, event);
    }),
  );

  const unannounced = seatIds.filter((_, i) => results[i]!.status === 'rejected');
  if (unannounced.length === 0) return;
  log.warn({ concertId, seats: unannounced }, 'SeatReleased publish failed, deferring to expiry sweeper');
  await Promise.all(
    unannounced.map((seatId) =>
      locks
        .restoreExpired({ concertId, seatId, userId, expiredAt: releasedAt })
        .catch((err: unknown) => log.error({ err, concertId, seatId }, 'Failed to schedule SeatReleased')),
    ),
  );
}
