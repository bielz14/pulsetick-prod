/**
 * Keeps the integration test away from the brokers the running services use.
 *
 * RabbitMQ: a dedicated vhost. Exchanges and queues are per vhost, so events published
 * by the test never reach core-worker (core.seat_events) or realtime-node
 * (realtime.seat-status), which consume on vhost "/".
 * Redis: a dedicated logical DB. Otherwise the dev booking-node container would see the
 * test's holds in the shared `seat-holds` index, and its expiry sweeper would announce
 * them as SeatReleased on vhost "/" — straight into core-worker again.
 *
 * Running against the shared vhost "/" or Redis DB 0 is refused unless
 * ALLOW_SHARED_BROKER=1 is set explicitly.
 */

export const TEST_VHOST = 'pulsetick-test';
export const TEST_REDIS_DB = 15;

export const DEFAULT_RABBITMQ_URL = `amqp://guest:guest@localhost:5672/${TEST_VHOST}`;
export const DEFAULT_REDIS_URL = `redis://localhost:6379/${TEST_REDIS_DB}`;

/** amqp://u:p@h:5672/<vhost> — empty path is the default vhost "/". */
export function vhostOf(amqpUrl: string): string {
  const path = new URL(amqpUrl).pathname;
  return path === '' || path === '/' ? '/' : decodeURIComponent(path.slice(1));
}

/** redis://h:6379/<db> — empty path is DB 0. */
export function redisDbOf(redisUrl: string): number {
  const db = new URL(redisUrl).pathname.slice(1);
  return db === '' ? 0 : Number.parseInt(db, 10);
}

export function assertIsolated(amqpUrl: string, redisUrl: string): void {
  if (process.env.ALLOW_SHARED_BROKER === '1') return;
  const problems: string[] = [];
  if (vhostOf(amqpUrl) === '/') {
    problems.push(`RABBITMQ_URL uses the shared vhost "/" — core-worker and realtime-node would consume the test events`);
  }
  if (redisDbOf(redisUrl) === 0) {
    problems.push(`REDIS_URL uses DB 0 — the dev booking-node sweeper would publish SeatReleased for test holds`);
  }
  if (problems.length > 0) {
    throw new Error(
      `Refusing to run the integration test on shared infrastructure:\n  - ${problems.join('\n  - ')}\n` +
        `Use a separate vhost / Redis DB (defaults: ${DEFAULT_RABBITMQ_URL}, ${DEFAULT_REDIS_URL}) ` +
        `or set ALLOW_SHARED_BROKER=1 if you really mean it.`,
    );
  }
}

/**
 * Creates the vhost (idempotent) and grants the AMQP user full rights on it through the
 * management API. Override the API with RABBITMQ_MANAGEMENT_URL (default http://<host>:15672).
 */
export async function ensureVhost(amqpUrl: string): Promise<void> {
  const url = new URL(amqpUrl);
  const vhost = vhostOf(amqpUrl);
  if (vhost === '/') return;
  const user = decodeURIComponent(url.username || 'guest');
  const pass = decodeURIComponent(url.password || 'guest');
  const api = process.env.RABBITMQ_MANAGEMENT_URL ?? `http://${url.hostname}:15672`;
  const headers = {
    authorization: 'Basic ' + Buffer.from(`${user}:${pass}`).toString('base64'),
    'content-type': 'application/json',
  };
  const v = encodeURIComponent(vhost);

  const put = async (path: string, body: unknown): Promise<void> => {
    let res: Response;
    try {
      res = await fetch(`${api}${path}`, { method: 'PUT', headers, body: JSON.stringify(body) });
    } catch (err) {
      throw new Error(
        `Cannot reach the RabbitMQ management API at ${api} (${(err as Error).message}). ` +
          `Create the vhost manually: docker compose exec rabbitmq sh -c ` +
          `"rabbitmqctl add_vhost ${vhost} && rabbitmqctl set_permissions -p ${vhost} ${user} '.*' '.*' '.*'"`,
      );
    }
    if (!res.ok) throw new Error(`RabbitMQ management PUT ${path} -> ${res.status} ${await res.text()}`);
  };

  await put(`/api/vhosts/${v}`, { description: 'booking-node integration tests (isolated from services)' });
  await put(`/api/permissions/${v}/${encodeURIComponent(user)}`, { configure: '.*', write: '.*', read: '.*' });
}
