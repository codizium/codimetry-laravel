<?php

namespace Codizium\Codimetry\Health;

/** One component's status, plus scalar extras such as latency_ms or backlog. */
final class Result
{
    /** @param  array<string, scalar|null>  $data */
    private function __construct(public readonly string $status, public readonly ?string $detail = null, public readonly array $data = []) {}

    public static function ok(array $data = []): self
    {
        return new self('ok', null, $data);
    }

    public static function degraded(?string $detail = null, array $data = []): self
    {
        return new self('degraded', $detail, $data);
    }

    public static function failing(?string $detail = null, array $data = []): self
    {
        return new self('failing', $detail, $data);
    }

    /** Accepts what a custom check returns: a Result, a bool, a status string, or null (ok). */
    public static function from(mixed $value): self
    {
        return match (true) {
            $value instanceof self => $value,
            $value === null, $value === true => self::ok(),
            $value === false => self::failing(),
            is_string($value) && in_array($value, ['ok', 'degraded', 'failing'], true) => new self($value),
            is_string($value) => self::failing($value),
            default => self::failing('Check returned '.get_debug_type($value)),
        };
    }

    public function with(array $data): self
    {
        return new self($this->status, $this->detail, [...$this->data, ...$data]);
    }

    /** @return array<string, scalar|null> */
    public function toArray(): array
    {
        return array_filter(['status' => $this->status, 'detail' => $this->detail === null ? null : mb_substr($this->detail, 0, 500), ...$this->data], fn ($v) => $v !== null);
    }
}
