import { Counter, Gauge, Histogram, Registry, collectDefaultMetrics } from 'prom-client';

/**
 * Prometheus metrics, served on GET /metrics (internal port only — nginx exposes /ws/* alone).
 * Alert rules: docker/prometheus/alerts.yml.
 */
export const registry = new Registry();
collectDefaultMetrics({ register: registry, prefix: 'realtime_' });

export const metrics = {
  eventsConsumed: new Counter({
    name: 'realtime_events_consumed_total',
    help: 'RabbitMQ events received, by event name.',
    labelNames: ['event'] as const,
    registers: [registry],
  }),
  contractViolations: new Counter({
    name: 'realtime_contract_violations_total',
    help: 'Events broadcast despite violating docs/api-contracts/events.json (format only).',
    labelNames: ['producer', 'event', 'field', 'issue'] as const,
    registers: [registry],
  }),
  deadLettered: new Counter({
    name: 'realtime_events_dead_lettered_total',
    help: 'Events rejected to the DLQ because no correct seat update could be built from them.',
    labelNames: ['producer', 'event', 'reason'] as const,
    registers: [registry],
  }),
  dlqMessages: new Gauge({
    name: 'realtime_dlq_messages',
    help: 'Messages waiting in the dead-letter queue (polled; -1 = unknown).',
    labelNames: ['queue'] as const,
    registers: [registry],
  }),
  seatUpdatesEmitted: new Counter({
    name: 'realtime_seat_updates_emitted_total',
    help: 'Seat status entries emitted to concert rooms (after coalescing).',
    registers: [registry],
  }),
  roomEmits: new Counter({
    name: 'realtime_room_emits_total',
    help: 'seats:update emits (one per concert room per batch).',
    registers: [registry],
  }),
  duplicatesDropped: new Counter({
    name: 'realtime_duplicate_events_total',
    help: 'Events skipped because their eventId was already processed.',
    registers: [registry],
  }),
  flushFailures: new Counter({
    name: 'realtime_batch_flush_failures_total',
    help: 'Batch flushes that failed and were retried (messages stayed unacked).',
    registers: [registry],
  }),
  flushDuration: new Histogram({
    name: 'realtime_batch_flush_duration_seconds',
    help: 'Time from flush start to RabbitMQ ack of the batch.',
    buckets: [0.001, 0.0025, 0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1],
    registers: [registry],
  }),
  bufferSize: new Gauge({
    name: 'realtime_batch_buffer_messages',
    help: 'Messages buffered and not yet acked.',
    registers: [registry],
  }),
  snapshotReads: new Counter({
    name: 'realtime_snapshot_reads_total',
    help: 'Hall snapshot HGETALLs (one may serve many coalesced subscribes).',
    labelNames: ['result'] as const,
    registers: [registry],
  }),
  snapshotReadDuration: new Histogram({
    name: 'realtime_snapshot_read_duration_seconds',
    help: 'Hall snapshot HGETALL duration.',
    buckets: [0.0005, 0.001, 0.0025, 0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 1],
    registers: [registry],
  }),
  subscribes: new Counter({
    name: 'realtime_subscribes_total',
    help: 'concert:subscribe requests by result.',
    labelNames: ['result'] as const,
    registers: [registry],
  }),
  sockets: new Gauge({
    name: 'realtime_connected_sockets',
    help: 'Sockets connected to THIS instance.',
    registers: [registry],
  }),
};

/** appId comes from the message; keep label cardinality bounded. */
export function producerLabel(appId: unknown): string {
  return typeof appId === 'string' && /^[A-Za-z0-9._-]{1,40}$/.test(appId) ? appId : 'unknown';
}
