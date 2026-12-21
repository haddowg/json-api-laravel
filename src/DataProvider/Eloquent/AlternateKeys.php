<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\DataProvider\Eloquent;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\IdEncoderInterface;
use haddowg\JsonApi\Resource\Field\StoredIdForms;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Translates between the wire ids of a type whose `Id` reads an alternate key and the
 * primary keys its rows keep inside storage.
 *
 * A type has an alternate key when its `Id` reads a column other than its model's
 * `getKeyName()`: `Id::make('identifier')` or `Id::make()->storedAs('identifier')`. The
 * `Id` declaration is the only source: the model's `getRouteKeyName()` is never read. A
 * wire id of such a type is decoded through its encoder and compared with that column
 * wherever it enters, and a row's wire id is read from it wherever it leaves. Foreign keys,
 * joins and paging keep the primary key. A computed id, or one rendered by
 * `serializeUsing()`, reads no column, so it maps back to the primary key.
 *
 * @internal
 */
final class AlternateKeys
{
    /**
     * The alternate-key column of each type, by type and the resource serving it.
     *
     * @var array<string, ?string>
     */
    private array $columns = [];

    /**
     * @param array<string, class-string<Model>>      $modelByType a `type → model class` map
     * @param \Closure(string): ?AbstractResource     $resourceOf  the resource serving a type
     * @param \Closure(string): ?IdEncoderInterface   $encoderOf   a type's id encoder
     */
    public function __construct(
        private readonly array $modelByType,
        private readonly \Closure $resourceOf,
        private readonly \Closure $encoderOf,
    ) {}

    /**
     * The column holding `$type`'s alternate key, or `null` when its `Id` reads the primary
     * key or no column.
     */
    public function column(string $type): ?string
    {
        $class = $this->modelByType[$type] ?? null;
        if ($class === null) {
            return null;
        }

        $resource = ($this->resourceOf)($type);
        $key = $type . "\0" . ($resource === null ? '' : \spl_object_id($resource));
        if (!\array_key_exists($key, $this->columns)) {
            $this->columns[$key] = self::alternateColumn(new $class(), self::idOf($resource));
        }

        return $this->columns[$key];
    }

    /**
     * The `Id` field `$resource` declares, or `null`.
     */
    public static function idOf(?AbstractResource $resource): ?Id
    {
        foreach ($resource?->allFields() ?? [] as $field) {
            if ($field instanceof Id) {
                return $field;
            }
        }

        return null;
    }

    /**
     * The column `$id` reads on `$model` when it is an alternate key: one that isn't the
     * model's primary key. `null` for an `Id` reading the primary key, a computed id or one
     * rendered by `serializeUsing()`.
     */
    public static function alternateColumn(Model $model, ?Id $id): ?string
    {
        if ($id === null || $id->column() === null || $id->rendersThroughSerializeHook()) {
            return null;
        }

        $column = $id->lookupColumn();

        return $column === $model->getKeyName() ? null : $column;
    }

    /**
     * The wire id of a value of `$type`'s alternate key, as its `Id` renders it: encoded
     * when the type has an encoder, else its string, in lower case when uuid-shaped.
     */
    public function wireIdOfValue(string $type, mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $encoder = ($this->encoderOf)($type);
        if ($encoder !== null) {
            return $encoder->encode($value);
        }

        $compared = StoredKey::comparable($value);

        return $compared === null ? null : StoredIdForms::comparable($compared);
    }

    /**
     * The wire id of `$model`, a row of `$type` whose `Id` reads the alternate key
     * `$column`.
     */
    public function wireIdOf(string $type, Model $model, string $column): ?string
    {
        return $this->wireIdOfValue($type, $model->getAttribute($column));
    }

    /**
     * The values `$wireIds` may be stored as in `$type`'s alternate key `$column`: each
     * decoded through the type's encoder, stored through the column's value-object cast,
     * and in lower and upper case when uuid-shaped. A wire id the encoder can't decode
     * names no row, so it adds nothing.
     *
     * @param iterable<mixed> $wireIds
     *
     * @return list<mixed>
     */
    public function storedForms(string $type, Model $model, string $column, iterable $wireIds): array
    {
        $encoder = ($this->encoderOf)($type);
        $forms = [];
        foreach ($wireIds as $wireId) {
            $value = $encoder !== null && \is_string($wireId) ? $encoder->decode($wireId) : $wireId;
            if ($value === null) {
                continue;
            }
            foreach (StoredIdForms::forms(null, [StoredKey::of($model, $column, $value)]) as $form) {
                $forms[] = $form;
            }
        }

        return $forms;
    }

    /**
     * A string that is the same for every form of one value of an alternate key, for
     * matching wire ids with values read back from storage.
     */
    public static function matchKey(mixed $value): ?string
    {
        $compared = StoredKey::comparable($value);

        return $compared === null ? null : StoredIdForms::comparable($compared);
    }

    /**
     * The primary keys, or the values of `$keyColumn` when given, of the `$type` rows whose
     * wire ids are `$wireIds`, keyed by each wire id as sent, in one query reading that key
     * and the alternate key. `$query`
     * starts the read, carrying the scope that decides which rows count; a wire id no row
     * holds is left out.
     *
     * @param Builder<Model>   $query
     * @param iterable<string> $wireIds
     *
     * @return array<string, mixed>
     */
    public function keysOfWireIds(string $type, Builder $query, string $column, iterable $wireIds, ?string $keyColumn = null): array
    {
        $wireIds = \is_array($wireIds) ? \array_values($wireIds) : \iterator_to_array($wireIds, false);
        $model = $query->getModel();
        $forms = $this->storedForms($type, $model, $column, $wireIds);
        if ($forms === []) {
            return [];
        }

        $byValue = [];
        $keyColumn ??= $model->getKeyName();
        foreach ($query->whereIn($model->qualifyColumn($column), $forms)->toBase()->get([$model->qualifyColumn($keyColumn) . ' as jsonapi_key', $model->qualifyColumn($column) . ' as jsonapi_alternate']) as $row) {
            $row = (array) $row;
            $valueKey = self::matchKey($row['jsonapi_alternate'] ?? null);
            if ($valueKey !== null) {
                $byValue[$valueKey] = $row['jsonapi_key'] ?? null;
            }
        }

        $encoder = ($this->encoderOf)($type);
        $keys = [];
        foreach ($wireIds as $wireId) {
            $value = $encoder !== null ? $encoder->decode($wireId) : $wireId;
            $valueKey = $value === null ? null : self::matchKey(StoredKey::of($model, $column, $value));
            $key = $valueKey === null ? null : $byValue[$valueKey] ?? null;
            if ($key !== null) {
                $keys[$wireId] = $key;
            }
        }

        return $keys;
    }

    /**
     * The wire ids of the `$type` rows whose primary keys, or `$keyColumn` when given, are
     * `$keys`, keyed by each key as {@see StoredIdForms::comparable()} gives it, in one query
     * reading that key and the alternate key. `$query` starts the read, carrying the scope
     * that decides which rows count; a key no row holds is left out.
     *
     * @param Builder<Model>  $query
     * @param iterable<mixed> $keys
     *
     * @return array<string, string>
     */
    public function wireIdsOfKeys(string $type, Builder $query, string $column, iterable $keys, ?string $keyColumn = null): array
    {
        $unique = [];
        foreach ($keys as $key) {
            $compared = StoredKey::comparable($key);
            if ($compared !== null) {
                foreach (StoredIdForms::forms(null, [$key]) as $form) {
                    $unique[StoredKey::comparable($form) ?? ''] = $form;
                }
            }
        }
        if ($unique === []) {
            return [];
        }

        $model = $query->getModel();
        $keyColumn ??= $model->getKeyName();
        $wireIds = [];
        foreach ($query->whereIn($model->qualifyColumn($keyColumn), \array_values($unique))->get(\array_values(\array_unique([$model->qualifyColumn($keyColumn), $model->qualifyColumn($column)]))) as $row) {
            $compared = StoredKey::comparable(StoredKey::on($row, $keyColumn));
            $wireId = $this->wireIdOf($type, $row, $column);
            if ($compared !== null && $wireId !== null) {
                $wireIds[StoredIdForms::comparable($compared)] = $wireId;
            }
        }

        return $wireIds;
    }
}
