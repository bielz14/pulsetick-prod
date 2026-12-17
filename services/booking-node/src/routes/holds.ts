import type { FastifyInstance, onRequestAsyncHookHandler } from 'fastify';
import type { SeatLockService } from '../services/redisLock.js';
import { ID_PATTERN } from './validation.js';

export interface HoldsRouteDeps {
  locks: SeatLockService;
  /** Verifies the Bearer token and sets request.userId (docs/api-contracts/auth.md). */
  auth: onRequestAsyncHookHandler;
}

interface HoldsParams {
  concertId: string;
}

// userId is NOT accepted from the client: it comes from the token's `sub` only.
// (Fastify's default Ajv setup strips unknown properties, so a stray userId is ignored.)
const paramsSchema = {
  type: 'object',
  required: ['concertId'],
  additionalProperties: false,
  properties: {
    concertId: { type: 'string', pattern: ID_PATTERN },
  },
} as const;

const holdsResponse = {
  type: 'object',
  properties: {
    concertId: { type: 'string' },
    seats: {
      type: 'array',
      items: {
        type: 'object',
        properties: {
          seatId: { type: 'string' },
          expiresAt: { type: 'string' },
        },
      },
    },
  },
} as const;

export async function holdsRoutes(app: FastifyInstance, deps: HoldsRouteDeps): Promise<void> {
  const { locks, auth } = deps;

  // The current user's live holds (e.g. to restore the hall view after a reload).
  app.get<{ Querystring: HoldsParams }>(
    '/holds',
    { onRequest: auth, schema: { querystring: paramsSchema, response: { 200: holdsResponse } } },
    async (request, reply) => {
      reply.header('cache-control', 'no-store');
      const { concertId } = request.query;
      const holds = await locks.getUserHolds(concertId, request.userId);
      return {
        concertId,
        seats: holds.map((h) => ({ seatId: h.seatId, expiresAt: h.expiresAt.toISOString() })),
      };
    },
  );
}
