<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Validation\Rules;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;

/**
 * Enforces a **version-specific** core
 * {@see \haddowg\JsonApi\Resource\Constraint\UuidFormat}. The native `uuid` rule
 * accepts any version, so a `uuid(4)` constraint (a specific version) ships as this rule,
 * which also checks the version nibble and the RFC variant (`8`, `9`, `a` or `b`), as the
 * pattern the documents carry and Symfony's strict `Uuid` do. A non-string value is left
 * to the type layer and skipped.
 */
final class UuidVersion implements ValidationRule
{
    public function __construct(private readonly int $version) {}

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
     * Whether the UUID's version nibble (the first character of the third group) equals
     * the required version.
     */
    private function isVersion(string $uuid): bool
    {
        $groups = \explode('-', $uuid);

        return isset($groups[2]) && $groups[2] !== '' && $groups[2][0] === (string) $this->version;
    }

    /**
     * Whether the first character of the fourth group carries the RFC variant bits `10`.
     */
    private static function isRfcVariant(string $uuid): bool
    {
        $groups = \explode('-', $uuid);

        return isset($groups[3]) && $groups[3] !== '' && \str_contains('89abAB', $groups[3][0]);
    }
}
