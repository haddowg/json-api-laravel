<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Validation\Rules;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;

/**
 * Enforces a core {@see \haddowg\JsonApi\Resource\Constraint\UuidFormat} as Symfony's strict
 * `Uuid` does in the bundle: a hyphenated UUID whose version is 1 to 8 (or exactly
 * `$version` when one is set) and whose variant is the RFC one (`8`, `9`, `a` or `b`). The
 * native `uuid` rule takes any hex in that shape, the nil UUID included. A non-string value
 * is left to the type layer and skipped.
 */
final class UuidVersion implements ValidationRule
{
    public function __construct(private readonly ?int $version = null) {}

    public function validate(string $attribute, mixed $value, \Closure $fail): void
    {
        if (!\is_string($value)) {
            return;
        }

        if (!Str::isUuid($value) || !$this->isVersion($value) || !self::isRfcVariant($value)) {
            $fail('validation.uuid')->translate();
        }
    }

    /**
     * Whether the UUID's version nibble (the first character of the third group) is the
     * required version, or any of 1 to 8 when none is set.
     */
    private function isVersion(string $uuid): bool
    {
        $nibble = \explode('-', $uuid)[2][0] ?? '';

        return $this->version === null
            ? $nibble !== '' && \str_contains('12345678', $nibble)
            : $nibble === (string) $this->version;
    }

    /**
     * Whether the first character of the fourth group carries the RFC variant bits `10`.
     */
    private static function isRfcVariant(string $uuid): bool
    {
        $nibble = \explode('-', $uuid)[3][0] ?? '';

        return $nibble !== '' && \str_contains('89abAB', $nibble);
    }
}
