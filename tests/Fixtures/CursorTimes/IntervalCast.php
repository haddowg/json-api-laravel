<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\CursorTimes;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * An interval kept as ISO 8601 text.
 *
 * @implements CastsAttributes<\DateInterval, \DateInterval>
 */
final class IntervalCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?\DateInterval
    {
        return \is_string($value) ? new \DateInterval($value) : null;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value instanceof \DateInterval ? $value->format('P%YY%MM%DDT%HH%IM%SS') : null;
    }
}
