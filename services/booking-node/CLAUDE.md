# Booking Service (Node.js / Fastify + Redis)

## Stack & Commands
- Node.js 20+, TypeScript (strict), Fastify, ioredis, amqplib.
- Dev: npm run dev | Build: npm run build
- Integration test: npm run test:integration — runs isolated in RabbitMQ vhost `pulsetick-test` and Redis DB 15 (test/isolation.ts). Never point it at vhost `/` or DB 0: core-worker and realtime-node would consume the test events.

## High-Load Rules
- No direct PostgreSQL access. Operate exclusively with Redis and RabbitMQ.
- Atomic Redis Locks: Reserve seats only via SET seat:{eventId}:{seatId} {userId} NX EX 600 or atomic Lua scripts. Never use GET-then-SET.
- Electronic Queue: Use Redis Sorted Sets (ZADD, ZRANK, ZREMRANGEBYRANK) in src/services/queueManager.ts.
- Reliable Publishing: Publish RabbitMQ messages via ConfirmChannel with persistent: true.
- Hot-path: Avoid heavy serialization or blocking calls in /reserve and /queue-status.

## Auth
- Contract: docs/api-contracts/auth.md. Tokens are verified locally (RS256, public key from JWT_PUBLIC_KEY_PEM or JWT_PUBLIC_KEY_FILE) in src/auth/; never call core-symfony to validate.
- userId comes only from the access token `sub` (request.userId). Never accept userId from body, query or headers.
