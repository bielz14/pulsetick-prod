import { EventName, type SeatReleaseReason } from '../contracts/events.js';
import type { SeatEvent } from '../batching/seatUpdateBatcher.js';

/**
 * Tolerant reader for docs/api-contracts/events.json.
 *
 * Two classes of problems:
 *  - FATAL: we cannot build a correct seat update (not JSON, no eventId to dedup by,
 *    no concertId/seatId/seatIds). The message is dead-lettered.
 *  - VIOLATION: the field breaks the contract format but the seat status is still
 *    known (eventId not a uuid, date without zone, unknown reason, missing userId...).
 *    The event IS broadcast; the violation is reported so the producer gets fixed.
 *
 * Seat status on screen must not depend on a producer's date formatting: a
 * SeatReserved with a bad expiresAt is still shown as "reserved", just without
 * the countdown (expiresAt is omitted rather than guessed).
 */

export interface ContractViolation {
  event: string;
  field: string;
  issue: string;
}

export type ParseResult =
  | { ok: true; event: SeatEvent; violations: ContractViolation[] }
  | { ok: false; reason: string; violations: ContractViolation[] };

const isStr = (v: unknown): v is string => typeof v === 'string' && v.length > 0;
const UUID_RE = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
// events.json "iso8601 with offset": extended form, seconds, Z or ±HH:MM (2026-11-18T15:10:00.000+03:00).
const ISO8601_OFFSET_RE = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/;
// Still an absolute instant, just not the contract's form (basic offset +0300, no seconds).
const ZONED_LENIENT_RE = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})$/;
const RELEASE_REASONS: ReadonlySet<string> = new Set<SeatReleaseReason>(['expired', 'cancelled', 'payment_failed']);

export interface InstantCheck {
  /** Normalized UTC "…Z" string, or null when the value is not an unambiguous instant. */
  value: string | null;
  /** Contract issue, if any (value may still be usable). */
  issue: string | null;
}

/**
 * "iso8601 with offset" from events.json. A zoned value in a non-contract form is still
 * used (it is an unambiguous instant) but reported; a value without offset is local
 * time of an unknown zone — never guessed.
 */
export function checkInstant(v: unknown): InstantCheck {
  if (typeof v !== 'string') return { value: null, issue: 'missing or not a string' };
  const ms = Date.parse(v);
  if (ISO8601_OFFSET_RE.test(v) && !Number.isNaN(ms)) return { value: new Date(ms).toISOString(), issue: null };
  if (ZONED_LENIENT_RE.test(v) && !Number.isNaN(ms)) {
    return { value: new Date(ms).toISOString(), issue: 'not the extended ISO-8601 form (Z or ±HH:MM, with seconds)' };
  }
  return { value: null, issue: 'not an ISO-8601 date-time with offset' };
}

/** @param name routing key (or AMQP `type`) = event name from events.json. */
export function parseEvent(name: string, body: Buffer): ParseResult {
  const violations: ContractViolation[] = [];
  const violate = (field: string, issue: string): void => void violations.push({ event: name, field, issue });
  const fail = (reason: string): ParseResult => ({ ok: false, reason, violations });

  let p: Record<string, unknown>;
  try {
    const parsed: unknown = JSON.parse(body.toString('utf8'));
    if (typeof parsed !== 'object' || parsed === null || Array.isArray(parsed)) return fail('body is not a JSON object');
    p = parsed as Record<string, unknown>;
  } catch {
    return fail('body is not valid JSON');
  }

  // Fatal for every event: dedup key and room.
  if (!isStr(p.eventId)) return fail('eventId missing');
  if (!UUID_RE.test(p.eventId)) violate('eventId', 'not a uuid');
  if (!isStr(p.concertId)) return fail('concertId missing');
  // Seat events carry the user; the concert-level ones (SalesOpened / SalesClosed) do not.
  const seatLevel = name === EventName.SeatReserved || name === EventName.SeatReleased || name === EventName.OrderPaid;
  if (seatLevel && !isStr(p.userId)) violate('userId', 'missing or not a string');

  const base = { eventId: p.eventId, concertId: p.concertId, userId: isStr(p.userId) ? p.userId : '' };

  switch (name) {
    case EventName.SeatReserved: {
      if (!isStr(p.seatId)) return fail('seatId missing');
      const { value: expiresAt, issue } = checkInstant(p.expiresAt);
      if (issue) violate('expiresAt', issue);
      return {
        ok: true,
        violations,
        event: { name, payload: { ...base, seatId: p.seatId, expiresAt: expiresAt ?? '' } },
      };
    }
    case EventName.SeatReleased: {
      if (!isStr(p.seatId)) return fail('seatId missing');
      const { value: releasedAt, issue } = checkInstant(p.releasedAt);
      if (issue) violate('releasedAt', issue);
      if (typeof p.reason !== 'string' || !RELEASE_REASONS.has(p.reason)) violate('reason', 'unknown value');
      return {
        ok: true,
        violations,
        event: {
          name,
          payload: {
            ...base,
            seatId: p.seatId,
            // Not used for display; kept as sent so nothing is invented.
            reason: (typeof p.reason === 'string' ? p.reason : '') as SeatReleaseReason,
            releasedAt: releasedAt ?? '',
          },
        },
      };
    }
    case EventName.OrderPaid: {
      if (!Array.isArray(p.seatIds) || !p.seatIds.every(isStr)) return fail('seatIds is not an array of strings');
      if (!isStr(p.orderId)) violate('orderId', 'missing or not a string');
      return {
        ok: true,
        violations,
        event: {
          name,
          payload: { ...base, orderId: isStr(p.orderId) ? p.orderId : '', seatIds: p.seatIds },
        },
      };
    }
    case EventName.SalesOpened: {
      if (!Array.isArray(p.soldSeatIds) || !p.soldSeatIds.every(isStr)) {
        return fail('soldSeatIds is not an array of strings');
      }
      const { value: openedAt, issue } = checkInstant(p.openedAt);
      if (issue) violate('openedAt', issue);
      return {
        ok: true,
        violations,
        event: {
          name,
          payload: { eventId: p.eventId, concertId: p.concertId, soldSeatIds: p.soldSeatIds, openedAt: openedAt ?? '' },
        },
      };
    }
    case EventName.SalesClosed: {
      const { value: closedAt, issue } = checkInstant(p.closedAt);
      if (issue) violate('closedAt', issue);
      return {
        ok: true,
        violations,
        event: { name, payload: { eventId: p.eventId, concertId: p.concertId, closedAt: closedAt ?? '' } },
      };
    }
    default:
      return fail(`unknown event "${name}"`);
  }
}
