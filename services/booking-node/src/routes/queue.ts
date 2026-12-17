import type { FastifyInstance, onRequestAsyncHookHandler } from 'fastify';
import type { QueueManager } from '../services/queueManager.js';
import { ID_PATTERN } from './validation.js';

export interface QueueRouteDeps {
  queue: QueueManager;
  /** Verifies the Bearer token and sets request.userId (docs/api-contracts/auth.md). */
  auth: onRequestAsyncHookHandler;
}

interface QueueParams {
  concertId: string;
}

const queueStatusResponse = {
  type: 'object',
  properties: {
    status: { type: 'string', enum: ['admitted', 'waiting', 'not_in_queue', 'sales_closed'] },
    position: { type: 'integer' },
    total: { type: 'integer' },
    admittedUntil: { type: 'string' },
  },
} as const;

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

export async function queueRoutes(app: FastifyInstance, deps: QueueRouteDeps): Promise<void> {
  const { queue, auth } = deps;

  app.post<{ Body: QueueParams }>(
    '/queue/join',
    { onRequest: auth, schema: { body: paramsSchema, response: { 200: queueStatusResponse, 410: queueStatusResponse } } },
    async (request, reply) => {
      const status = await queue.join(request.body.concertId, request.userId);
      // SalesClosed received: the concert sells nothing anymore.
      return status.status === 'sales_closed' ? reply.code(410).send(status) : status;
    },
  );

  // Polled by browsers during a flash sale: one Redis round trip (+ cached token check).
  app.get<{ Querystring: QueueParams }>(
    '/queue-status',
    { onRequest: auth, schema: { querystring: paramsSchema, response: { 200: queueStatusResponse } } },
    async (request, reply) => {
      reply.header('cache-control', 'no-store');
      return queue.status(request.query.concertId, request.userId);
    },
  );
}
