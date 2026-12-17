# PulseTick - High-Load Architecture Map

## System Overview
High-load ticketing platform (target: 5000+ RPS on flash sales).
Nginx reverse proxy routing (docker/nginx/default.conf):
- /api/booking/* -> services/booking-node (Fastify + Redis)
- /api/* -> services/core-symfony (PHP 8.3 / Symfony + PostgreSQL)
- /ws/* -> services/realtime-node (Node.js + Socket.io)
- / -> frontend (React + TypeScript)

## Service Responsibilities
1. services/booking-node: Hot path. Electronic waiting room (Redis Sorted Sets), atomic seat locks (Redis SET NX EX / Lua), and publishing SeatReserved to RabbitMQ. Direct PostgreSQL access is forbidden.
2. services/core-symfony: Source of truth. Order lifecycle, billing, ticket generation, async RabbitMQ consumers via Symfony Messenger.
3. services/realtime-node: Live hall seat status broadcasts to browsers via WebSockets.

## Shared Contracts
- RabbitMQ event schemas live in docs/api-contracts/events.json.
- Any schema change must update events.json and synchronize DTOs across services and frontend/src/types/.

## Strict High-Load Rules
- No synchronous HTTP calls between services on the booking hot path. Use RabbitMQ only.
- Idempotency is mandatory: all RabbitMQ consumers and payment endpoints must deduplicate by eventId / idempotencyKey.
- No blocking database queries during peak seat status reads.
