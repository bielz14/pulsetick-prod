<?php

declare(strict_types=1);

namespace App\Messenger;

use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Uid\Uuid;

/**
 * Reads one decoded event body and validates each field against its type in
 * docs/api-contracts/events.json ("formats" section) — exactly, nothing stricter.
 * Every violation is a MessageDecodingFailedException naming event and field.
 */
final class ContractPayload
{
    /**
     * "iso8601 with offset": extended (2026-11-18T12:10:00.000Z) or basic
     * (20261118T121000Z) ISO 8601 date-time, optional seconds and fraction,
     * mandatory UTC designator or offset (Z, +03, +0300, +03:00).
     * Producers emit the extended form; consumers accept every form with offset.
     */
    private const ISO8601_WITH_OFFSET = '/^(?:\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?|\d{8}T\d{4}(?:\d{2}(?:\.\d+)?)?)(?:Z|[+-]\d{2}(?::?\d{2})?)$/';

    /** @param array<mixed> $data */
    private function __construct(
        private readonly string $event,
        private readonly array $data,
    ) {
    }

    public static function fromJson(string $event, string $body): self
    {
        try {
            $data = json_decode($body, true, 4, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new MessageDecodingFailedException(sprintf('%s: body is not valid JSON.', $event), 0, $e);
        }

        if (!\is_array($data) || array_is_list($data)) {
            throw new MessageDecodingFailedException(sprintf('%s: body must be a JSON object.', $event));
        }

        return new self($event, $data);
    }

    public function has(string $field): bool
    {
        return \array_key_exists($field, $this->data);
    }

    public function string(string $field): string
    {
        $value = $this->data[$field] ?? null;
        if (!\is_string($value) || '' === $value) {
            throw $this->violation($field, 'must be a non-empty string');
        }

        return $value;
    }

    /** "uuid", returned in canonical lowercase RFC 4122 form so dedup keys are stable. */
    public function uuid(string $field): string
    {
        $value = $this->string($field);
        if (!Uuid::isValid($value)) {
            throw $this->violation($field, 'must be a UUID');
        }

        return Uuid::fromString($value)->toRfc4122();
    }

    public function iso8601WithOffset(string $field): \DateTimeImmutable
    {
        $value = $this->string($field);
        if (1 !== preg_match(self::ISO8601_WITH_OFFSET, $value)) {
            throw $this->violation($field, 'must be an ISO 8601 date-time with UTC designator or offset');
        }

        try {
            $date = new \DateTimeImmutable($value);
        } catch (\Exception $e) {
            throw new MessageDecodingFailedException(sprintf('%s: "%s" is not a valid date.', $this->event, $field), 0, $e);
        }

        // PHP silently rolls over impossible dates (2026-02-30 -> 2026-03-02).
        if (false !== ($errors = \DateTimeImmutable::getLastErrors()) && $errors['warning_count'] > 0) {
            throw $this->violation($field, 'is not a valid calendar date');
        }

        return $date;
    }

    /**
     * @template T of \BackedEnum
     *
     * @param class-string<T> $enum
     *
     * @return T
     */
    public function enum(string $field, string $enum): \BackedEnum
    {
        $value = $this->string($field);

        return $enum::tryFrom($value) ?? throw $this->violation($field, sprintf(
            'must be one of %s',
            implode(' | ', array_map(static fn (\BackedEnum $case): string => (string) $case->value, $enum::cases())),
        ));
    }

    private function violation(string $field, string $rule): MessageDecodingFailedException
    {
        return new MessageDecodingFailedException(sprintf('%s: "%s" %s.', $this->event, $field, $rule));
    }
}
