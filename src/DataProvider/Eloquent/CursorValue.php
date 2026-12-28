<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\DataProvider\Eloquent;

use haddowg\JsonApi\Collection\Keyset\CursorTokenMinter;
use haddowg\JsonApi\Exception\CursorStale;
use Illuminate\Database\Eloquent\Model;

/**
 * The value a cursor carries for a model's column: what the column holds, since the database
 * orders by that whatever a cast or an accessor reads it as.
 *
 * Where the model reads the column through an accessor, or a cast that may give another value, the
 * column's own value stands behind {@see HELD}, which tells it from the attribute's value an earlier
 * cursor holds. Bytes that are no UTF-8 text stand behind {@see BYTES} as base64, since a cursor is
 * JSON.
 *
 * @internal
 */
final class CursorValue
{
    /**
     * Starts a cursor value that is what the column holds.
     */
    private const string HELD = "\u{1}";

    /**
     * Starts a cursor value that is the base64 of the bytes the column holds.
     */
    private const string BYTES = "\u{2}";

    /**
     * The casts whose stored value a cursor carries as it is, with nothing to tell apart: a scalar's,
     * and a date's, whose earlier forms {@see EloquentKeyset} reads.
     */
    private const array PLAIN = [
        'bool', 'boolean', 'date', 'datetime', 'decimal', 'double', 'float', 'hashed', 'immutable_date',
        'immutable_datetime', 'int', 'integer', 'real', 'string', 'timestamp',
    ];

    /**
     * The cursor value of the column behind `$attribute`: the attribute's own value for one with no
     * column, or whose column reads as no scalar.
     */
    public static function mint(Model $model, string $attribute): mixed
    {
        $columns = $model->getAttributes();
        $stored = $columns[$attribute] ?? null;
        if (!\array_key_exists($attribute, $columns) || ($stored !== null && !\is_scalar($stored))) {
            return $model->getAttribute($attribute);
        }

        if (\is_string($stored) && !\mb_check_encoding($stored, 'UTF-8')) {
            return self::BYTES . \base64_encode($stored);
        }

        return self::converts($model, $attribute) || (\is_string($stored) && self::isMarked($stored))
            ? self::HELD . \json_encode($stored, \JSON_THROW_ON_ERROR)
            : $stored;
    }

    /**
     * What the column holds for the cursor value `$value`. An unmarked one on a column the model
     * converts is the attribute's value, from an earlier cursor. It is read back where it names one
     * stored value, and refused otherwise, since it marks no place in the column's order.
     *
     * @throws CursorStale
     */
    public static function read(Model $model, string $attribute, mixed $value, string $parameter): mixed
    {
        if (\is_string($value) && self::isMarked($value)) {
            $text = \substr($value, 1);
            if ($value[0] === self::BYTES) {
                $bytes = \base64_decode($text, true);

                return $bytes !== false ? $bytes : throw new CursorStale($parameter);
            }
            $stored = \json_decode($text, true);

            return ($stored === null || \is_scalar($stored)) && \json_last_error() === \JSON_ERROR_NONE ? $stored : throw new CursorStale($parameter);
        }

        if (!self::converts($model, $attribute)) {
            return $value;
        }

        try {
            return self::storedAs($model, $attribute, $value) ?? throw new CursorStale($parameter);
        } catch (CursorStale $stale) {
            throw $stale;
        } catch (\Throwable) {
            // The cast or the mutator refuses the value.
            throw new CursorStale($parameter);
        }
    }

    private static function isMarked(string $value): bool
    {
        return \str_starts_with($value, self::HELD) || \str_starts_with($value, self::BYTES);
    }

    /**
     * Whether the model may read the column as another value than it holds.
     */
    private static function converts(Model $model, string $attribute): bool
    {
        if (self::hasAccessor($model, $attribute)) {
            return true;
        }

        $cast = $model->getCasts()[$attribute] ?? null;
        if (!\is_string($cast)) {
            return $cast !== null;
        }

        return !\in_array(\strtolower(\explode(':', $cast, 2)[0]), self::PLAIN, true) && !\is_subclass_of($cast, \BackedEnum::class);
    }

    private static function hasAccessor(Model $model, string $attribute): bool
    {
        return $model->hasGetMutator($attribute) || $model->hasAttributeGetMutator($attribute);
    }

    /**
     * The stored value the attribute's value `$value` names, or null when it names none. An accessor
     * may give its value for more than one stored value, so none of its values names one.
     */
    private static function storedAs(Model $model, string $attribute, mixed $value): mixed
    {
        if (!\is_scalar($value) || self::hasAccessor($model, $attribute)) {
            return null;
        }

        // A column read as a date or an interval has always had its own value in the cursor, as has
        // one whose cast gives the text it holds.
        $read = self::tryReading($model, $attribute, $value);
        if ($read instanceof \DateTimeInterface || $read instanceof \DateInterval || self::form($read) === (string) $value) {
            return $value;
        }

        $stored = self::written($model, $attribute, $value);

        // An encrypting cast writes the value another way each time.
        return $stored !== null
            && $stored === self::written($model, $attribute, $value)
            && self::form(self::reading($model, $attribute, $stored)) === (string) $value
            ? $stored
            : null;
    }

    private static function written(Model $model, string $attribute, mixed $value): mixed
    {
        $row = $model->newInstance();
        $row->setAttribute($attribute, $value);

        return $row->getAttributes()[$attribute] ?? null;
    }

    private static function tryReading(Model $model, string $attribute, mixed $stored): mixed
    {
        try {
            return self::reading($model, $attribute, $stored);
        } catch (\Throwable) {
            return null;
        }
    }

    private static function reading(Model $model, string $attribute, mixed $stored): mixed
    {
        return $model->newInstance()->setRawAttributes([$attribute => $stored])->getAttribute($attribute);
    }

    private static function form(mixed $value): ?string
    {
        $form = CursorTokenMinter::coerce($value);

        return $form === null ? null : (string) $form;
    }
}
