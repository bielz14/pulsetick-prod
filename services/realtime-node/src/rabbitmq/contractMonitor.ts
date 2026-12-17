import type { Logger } from '../logger.js';
import { metrics } from '../metrics.js';
import type { ContractViolation } from './eventParser.js';

/**
 * Counts contract problems per (producer, event, field, issue) and logs one summary
 * per interval instead of a line per message — at flash-sale rates a broken producer
 * would otherwise flood the logs. Totals are exposed on /health.
 */
export class ContractMonitor {
  private window = new Map<string, { count: number; sample: unknown }>();
  private totals = { violations: 0, deadLettered: 0 };
  private timer: NodeJS.Timeout | null = null;

  constructor(
    private readonly logger: Logger,
    private readonly intervalMs = 10_000,
  ) {}

  start(): void {
    this.timer ??= setInterval(() => this.report(), this.intervalMs);
    this.timer.unref();
  }

  stop(): void {
    if (this.timer) clearInterval(this.timer);
    this.timer = null;
    this.report();
  }

  get stats(): { violations: number; deadLettered: number } {
    return { ...this.totals };
  }

  violation(producer: string, v: ContractViolation, sample: unknown): void {
    this.totals.violations++;
    metrics.contractViolations.inc({ producer, event: v.event, field: v.field, issue: v.issue });
    this.bump(`violation|${producer}|${v.event}|${v.field}|${v.issue}`, sample);
  }

  deadLettered(producer: string, event: string, reason: string, sample: unknown): void {
    this.totals.deadLettered++;
    metrics.deadLettered.inc({ producer, event: event || 'unknown', reason });
    this.bump(`dead-lettered|${producer}|${event}|${reason}`, sample);
  }

  private bump(key: string, sample: unknown): void {
    const entry = this.window.get(key);
    if (entry) entry.count++;
    else this.window.set(key, { count: 1, sample });
  }

  private report(): void {
    if (this.window.size === 0) return;
    const problems = [...this.window].map(([key, { count, sample }]) => {
      const [kind, producer, event, ...rest] = key.split('|');
      return { kind, producer, event, detail: rest.join(' / '), count, sample };
    });
    this.window = new Map();
    this.logger.warn({ problems }, 'Events violating docs/api-contracts/events.json');
  }
}
