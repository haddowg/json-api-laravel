<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\CursorTimes;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;

/**
 * Reads a text column as the value object its argument names.
 *
 * @implements CastsAttributes<object, mixed>
 */
final readonly class ObjectCast implements CastsAttributes
{
    /**
     * @param class-string<Tempo|Code> $class
     */
    public function __construct(private string $class) {}

    public function get(Model $model, string $key, mixed $value, array $attributes): ?object
    {
        return \is_string($value) ? new ($this->class)($value) : null;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value instanceof Tempo ? $value->marking : ($value instanceof Code ? (string) $value : null);
    }
}
