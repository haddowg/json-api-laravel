<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\CursorCasts;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;

/**
 * Reads 16 bytes as a UUID object, whose text is the UUID.
 *
 * @implements CastsAttributes<UuidInterface, UuidInterface|string>
 */
final class BytesCast implements CastsAttributes
{
    public function get(Model $model, string $key, mixed $value, array $attributes): ?UuidInterface
    {
        return \is_string($value) ? Uuid::fromBytes($value) : null;
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        return $value instanceof UuidInterface ? $value->getBytes() : (\is_string($value) ? $value : null);
    }
}
