/**
 * Validator generated from docs/api-contracts/events.json itself (no copy of the schema),
 * so a contract change is enforced on this producer's tests immediately.
 *
 * Type notation of events.json:
 *   "string"            non-empty string
 *   "uuid"              RFC 4122 uuid (8-4-4-4-12 hex)
 *   "iso8601 with offset"  extended ISO-8601 date-time with seconds and a mandatory
 *                       Z or ±HH:MM offset: 2026-11-18T12:10:00.000Z, 2026-11-18T15:10:00+03:00
 *   "a | b | c"         one of the listed values
 *   ["<type>"]          array whose items match <type>
 * Every field is required and no extra fields are allowed.
 * Mirror: services/core-symfony/tests/Contract/EventContract.php — keep the rules identical.
 */
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';

type FieldSpec = string | FieldSpec[];
type Contract = Record<string, Record<string, FieldSpec>>;

export const CONTRACT_PATH = fileURLToPath(new URL('../../../docs/api-contracts/events.json', import.meta.url));

const UUID_RE = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
// events.json "formats": extended form, seconds required, offset mandatory (no local time).
const ISO8601_OFFSET_RE = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/;

export function loadContract(path = CONTRACT_PATH): Contract {
  return (JSON.parse(readFileSync(path, 'utf8')) as { events: Contract }).events;
}

function checkValue(spec: FieldSpec, value: unknown, path: string, errors: string[]): void {
  if (Array.isArray(spec)) {
    if (spec.length !== 1) throw new Error(`events.json: array type at ${path} must have exactly one item type`);
    if (!Array.isArray(value)) return void errors.push(`${path}: expected array, got ${JSON.stringify(value)}`);
    value.forEach((item, i) => checkValue(spec[0]!, item, `${path}[${i}]`, errors));
    return;
  }
  if (spec.includes('|')) {
    const allowed = spec.split('|').map((s) => s.trim());
    if (typeof value !== 'string' || !allowed.includes(value)) {
      errors.push(`${path}: expected one of ${allowed.join(', ')}, got ${JSON.stringify(value)}`);
    }
    return;
  }
  const ok = (() => {
    switch (spec) {
      case 'string':
        return typeof value === 'string' && value.length > 0;
      case 'uuid':
        return typeof value === 'string' && UUID_RE.test(value);
      case 'iso8601 with offset':
        return typeof value === 'string' && ISO8601_OFFSET_RE.test(value) && !Number.isNaN(Date.parse(value));
      default:
        // Fail loudly on notation this validator does not know yet — never pass silently.
        throw new Error(`events.json: unsupported type "${spec}" at ${path}; extend test/contract.ts`);
    }
  })();
  if (!ok) errors.push(`${path}: expected ${spec}, got ${JSON.stringify(value)}`);
}

/** Contract errors of one event body; empty array = valid. */
export function contractErrors(contract: Contract, eventName: string, body: unknown): string[] {
  const schema = contract[eventName];
  if (!schema) return [`unknown event "${eventName}" (not in events.json)`];
  if (typeof body !== 'object' || body === null || Array.isArray(body)) return ['body is not a JSON object'];

  const errors: string[] = [];
  const record = body as Record<string, unknown>;
  for (const field of Object.keys(record)) {
    if (!(field in schema)) errors.push(`${eventName}.${field}: not in contract`);
  }
  for (const [field, spec] of Object.entries(schema)) {
    if (!(field in record)) errors.push(`${eventName}.${field}: missing`);
    else checkValue(spec, record[field], `${eventName}.${field}`, errors);
  }
  return errors;
}
