# PulseTick Architecture

- Client (React SPA) -> Nginx Reverse Proxy
- Nginx /api/booking/* -> booking-node (Fastify + Redis)
- Nginx /api/* -> core-symfony (PHP / Symfony + PostgreSQL)
- Nginx /ws/* -> realtime-node (Socket.io + Redis Adapter)
- Async Event Bus: RabbitMQ (SeatReserved, SeatReleased, OrderPaid, SalesOpened, SalesClosed)

## Who decides what

- **booking-node** takes holds (Redis `SET NX EX` / Lua) on the hot path.
- **core-symfony / PostgreSQL** is the single arbiter of how a hold ends: expired
  (`core-expirer`, every 200 ms), cancelled by the buyer, payment failed, or sold.
  Paying and expiring lock the same seat rows, so exactly one of them wins — no
  time margin. Money that arrives after the hold ended is refunded automatically.
- booking-node's Redis lock lives hold + `HOLD_GRACE_SEC` and is dropped when core's
  `SeatReleased` arrives, so a seat is never free in Redis while PostgreSQL still
  holds it. booking-node's own sweeper only announces holds core never heard of.

## Event flow (exchange `pulsetick.events`, topic, routing key = event name)

Every event core-symfony produces is written to the outbox table in the same
transaction as the state change and published by `core-outbox-relay`, which wakes on
PostgreSQL `NOTIFY` (milliseconds after the commit).

| Event | Publisher | Consumers |
|---|---|---|
| SeatReserved | booking-node, `POST /reserve` | core-symfony (`core.seat_events`), realtime-node |
| SeatReleased `expired` | core-symfony `app:holds:expire` (hold expiry); booking-node safety net for holds core never recorded | booking-node (drops lock), realtime-node, core (no-op for its own) |
| SeatReleased `cancelled` | core-symfony `POST /api/orders/{id}/cancel`, `DELETE /api/orders/{id}/seats/{seatId}`; booking-node when a reservation could not be announced | booking-node, realtime-node, core-symfony |
| SeatReleased `payment_failed` | core-symfony, payment webhook reporting a decline | booking-node, realtime-node |
| OrderPaid | core-symfony, payment webhook reporting success | booking-node (seat sold in Redis), realtime-node |
| SalesOpened | core-symfony `app:sales:open` (draft -> on_sale; re-run on an on_sale concert re-announces it). `soldSeatIds` = seats already sold in PostgreSQL (presale, comps) | booking-node (seats sold in Redis), realtime-node (seats `sold` in the hall snapshot `hall:{concertId}`) |
| SalesClosed | core-symfony `app:holds:expire` (concert started / closed / cancelled) | booking-node (drops every key of the concert, answers 410), realtime-node (hall snapshot expires after `HALL_TTL_AFTER_CLOSE_SEC`) |

## Payments (provider-neutral)

1. `POST /api/orders/{id}/payments` (JWT, `Idempotency-Key`) opens one attempt at the
   active provider (`PAYMENT_PROVIDER`) and returns its `confirmationUrl`.
2. The provider calls `POST /api/payments/webhook/{provider}` (signature over the raw
   body, checked by the adapter) with the final result.
3. `GET /api/payments/{id}` lets the buyer poll; tickets are listed once paid.

A real provider is one class implementing `App\Payment\PaymentProvider`. The sandbox
adapter takes no money: `php bin/console app:payments:sandbox-complete <paymentId> succeeded|failed`.

## Redis Cluster

All keys of a concert carry the hash tag `{concertId}` (`seat:{c}:s`, `seat-holds:{c}`,
`queue:{c}...`, `concert:{c}:closed`), so every Lua script touches one slot. The two
global work lists (`queue:concerts`, `seat-holds:concerts`) are only used outside scripts.
