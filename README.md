# PulseTick — Production Deployment

Production configuration of [PulseTick](https://github.com/bielz14/pulsetick), a high-load
microservice ticketing platform (Symfony 7 / PHP 8.3, Node.js / TypeScript, PostgreSQL, Redis,
RabbitMQ, Socket.io, React).

The development repository runs everything with live-mounted code. This repository builds
immutable images and deploys them either to one host or to separate servers per role.

Deployment guide: [DEPLOY.md](DEPLOY.md).

## Layout

- `docker-compose.build.yml`, `Makefile` — build the four images (core-symfony, booking-node,
  realtime-node, gateway with the frontend) with multi-stage Dockerfiles, push them to a registry
  or export them as an archive.
- `deploy/<role>/` — one Compose project per server role, each with its own `.env.example`:

  | Role | Runs |
  |---|---|
  | `postgres`, `redis`, `rabbitmq` | Stateful infrastructure, published only on a private IP |
  | `workers` | Exactly one server: database migrations, Messenger consumers, outbox relay, hold expirer, scheduler |
  | `core` | Symfony API on PHP-FPM (scale horizontally) |
  | `booking` | Booking service replicas (Fastify + Redis) |
  | `realtime` | Socket.io replicas |
  | `gateway` | Nginx + frontend; upstream lists are generated from env at start |
  | `monitoring` | Prometheus |

- `docker-compose.yml` — everything on a single host.
- `scripts/jwt-keys.sh` — generates the RS256 key pair once (private key for core/workers,
  public key for booking/realtime).

Secrets are never committed: every role reads them from its own `.env` (ignored by git), and
JWT keys live in `secrets/` (ignored).
