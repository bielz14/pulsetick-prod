import type { Logger } from '../logger.js';
import { metrics } from '../metrics.js';
import type { SeatEventConsumer } from './consumer.js';

/**
 * Polls the dead-letter queue depth into the realtime_dlq_messages gauge and raises
 * an in-service alert (error log) whenever the DLQ grows — nothing consumes it, so
 * every message there is a seat update that never reached the hall.
 * Prometheus alerts on the same gauge: docker/prometheus/alerts.yml.
 */
export class DlqWatcher {
  private timer: NodeJS.Timeout | null = null;
  private last: number | null = null;

  constructor(
    private readonly consumer: SeatEventConsumer,
    private readonly logger: Logger,
    private readonly intervalMs: number,
  ) {}

  start(): void {
    if (this.timer) return;
    void this.poll();
    this.timer = setInterval(() => void this.poll(), this.intervalMs);
    this.timer.unref();
  }

  stop(): void {
    if (this.timer) clearInterval(this.timer);
    this.timer = null;
  }

  async poll(): Promise<void> {
    const queue = this.consumer.deadLetterQueue;
    const depth = await this.consumer.deadLetterDepth();
    metrics.dlqMessages.set({ queue }, depth ?? -1);
    if (depth === null) return;

    if (depth > 0 && (this.last === null || depth > this.last)) {
      this.logger.error(
        { alert: 'RealtimeDeadLetterQueueGrowing', queue, depth, previous: this.last },
        'Dead-letter queue is growing: seat updates are being dropped. Inspect messages and fix the producer',
      );
    } else if (depth === 0 && this.last !== null && this.last > 0) {
      this.logger.info({ queue }, 'Dead-letter queue drained');
    }
    this.last = depth;
  }
}
