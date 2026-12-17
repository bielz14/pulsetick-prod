<?php

declare(strict_types=1);

namespace App\Tests\Contract;

/**
 * Validator generated from docs/api-contracts/events.json itself (no copy of the
 * schema), so a contract change is enforced on this producer's tests immediately.
 *
 * Type notation of events.json:
 *   "string"     non-empty string
 *   "uuid"       RFC 4122 uuid (8-4-4-4-12 hex)
 *   "iso8601 with offset"  extended ISO-8601 date-time with seconds and a mandatory
 *                Z or ±HH:MM offset: 2026-11-18T12:10:00.000Z, 2026-11-18T15:10:00+03:00
 *   "a | b | c"  one of the listed values
 *   ["<type>"]   list whose items match <type>
 * Every field is required and no extra fields are allowed.
 *
 * Mirror: services/booking-node/test/contract.ts — keep the rules identical.
 * The file is found at ../../docs/api-contracts/events.json (repository checkout)
 * or at the path in env PULSETICK_EVENTS_CONTRACT (e.g. inside a container that
 * mounts only this service).
 */
final class EventContract
{
    private const UUID_RE = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';
    /** events.json "formats": extended form, seconds required, offset mandatory (no local time). */
    private const ISO8601_OFFSET_RE = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/';

    /** @param array<string, array<string, string|list<mixed>>> $events */
    private function __construct(private readonly array $events)
    {
    }

    public static function path(): string
    {
        $fromEnv = $_SERVER['PULSETICK_EVENTS_CONTRACT'] ?? $_ENV['PULSETICK_EVENTS_CONTRACT'] ?? getenv('PULSETICK_EVENTS_CONTRACT');

        return \is_string($fromEnv) && '' !== $fromEnv
            ? $fromEnv
            : \dirname(__DIR__, 4).'/docs/api-contracts/events.json';
    }

    /** Null when the contract file is not reachable (caller decides: skip or fail). */
    public static function load(?string $path = null): ?self
    {
        $path ??= self::path();
        if (!is_file($path)) {
            return null;
        }

        $data = json_decode((string) file_get_contents($path), true, 512, \JSON_THROW_ON_ERROR);

        return new self($data['events']);
    }

    /**
     * Contract errors of one event body; empty list = valid.
     *
     * @return list<string>
     */
    public function errors(string $eventName, mixed $body): array
    {
        $schema = $this->events[$eventName] ?? null;
        if (null === $schema) {
            return [sprintf('unknown event "%s" (not in events.json)', $eventName)];
        }
        // json_decode(..., true) turns {} into [] and [..] into a list; a body must be an object.
        if (!\is_array($body) || ([] !== $body && array_is_list($body))) {
            return ['body is not a JSON object'];
        }

        $errors = [];
        foreach (array_keys($body) as $field) {
            if (!\array_key_exists($field, $schema)) {
                $errors[] = sprintf('%s.%s: not in contract', $eventName, $field);
            }
        }
        foreach ($schema as $field => $spec) {
            if (!\array_key_exists($field, $body)) {
                $errors[] = sprintf('%s.%s: missing', $eventName, $field);
                continue;
            }
            $this->check($spec, $body[$field], $eventName.'.'.$field, $errors);
        }

        return $errors;
    }

    /** @param list<string> $errors */
    private function check(mixed $spec, mixed $value, string $path, array &$errors): void
    {
        if (\is_array($spec)) {
            if (1 !== \count($spec)) {
                throw new \LogicException(sprintf('events.json: array type at %s must have exactly one item type', $path));
            }
            if (!\is_array($value) || !array_is_list($value)) {
                $errors[] = sprintf('%s: expected array, got %s', $path, json_encode($value));

                return;
            }
            foreach ($value as $i => $item) {
                $this->check($spec[0], $item, sprintf('%s[%d]', $path, $i), $errors);
            }

            return;
        }

        if (str_contains($spec, '|')) {
            $allowed = array_map('trim', explode('|', $spec));
            if (!\is_string($value) || !\in_array($value, $allowed, true)) {
                $errors[] = sprintf('%s: expected one of %s, got %s', $path, implode(', ', $allowed), json_encode($value));
            }

            return;
        }

        $ok = match ($spec) {
            'string' => \is_string($value) && '' !== $value,
            'uuid' => \is_string($value) && 1 === preg_match(self::UUID_RE, $value),
            'iso8601 with offset' => \is_string($value) && 1 === preg_match(self::ISO8601_OFFSET_RE, $value) && false !== strtotime($value),
            // Fail loudly on notation this validator does not know yet — never pass silently.
            default => throw new \LogicException(sprintf('events.json: unsupported type "%s" at %s; extend %s', $spec, $path, self::class)),
        };
        if (!$ok) {
            $errors[] = sprintf('%s: expected %s, got %s', $path, $spec, json_encode($value));
        }
    }
}
