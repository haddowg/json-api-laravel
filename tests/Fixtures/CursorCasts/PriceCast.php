<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\CursorCasts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Reads a column of cents as an amount in text, which it writes back as the same cents.
 *
 * @implements CastsAttributes<string, string>
 */
final class PriceCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return \is_numeric($value) ? \number_format((int) $value / 100, 2, '.', '') : null;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?int
    {
        return \is_numeric($value) ? (int) \round((float) $value * 100) : null;
    }
}
