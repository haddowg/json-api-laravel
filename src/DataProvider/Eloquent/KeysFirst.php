<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\DataProvider\Eloquent;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\Relations\HasOneOrManyThrough;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;

/**
 * A list read as two queries. The keys query is the read's own query, with its global scopes,
 * filters, order and window, selecting only the model's key and what the caller reads off a
 * row before it is loaded: the join row of a pivot relation, the keyset values a cursor mints
 * from, and the column a relation partitions its rows by. The load query then reads the whole
 * rows by key, under the model's global scopes and eager loads, and they are put back in the
 * keys query's order. A database sorting rows no index orders then sorts keys rather than whole
 * rows, so one wide row can't run the sort out of memory.
 *
 * A join the read adds beyond its relation's own may repeat a row, so the keys query then
 * selects distinct keys and order values. A row gone by the time it loads drops out of the page.
 *
 * @internal
 */
final class KeysFirst
{
    /**
     * The most keys one load query names.
     */
    public const int LOAD_CHUNK = 1000;

    /**
     * The prefix of the aliases a cursor level reading its value from the query selects under.
     */
    private const string SELECTED_PREFIX = 'jsonapi_keyset_';

    private readonly Model $model;

    /**
     * The keys row each loaded model was read for.
     *
     * @var \WeakMap<Model, Model>
     */
    private \WeakMap $keysRows;

    /**
     * @param Builder<Model>                                 $builder the read's query, filtered and ordered
     * @param int                                            $ownJoins the joins the read's relation makes, which never repeat a row
     * @param BelongsToMany<Model, Model, *, *>|null         $pivot   the relation whose join row each row carries
     * @param list<string>                                   $values  the model's columns the caller reads off a keys row
     */
    private function __construct(
        private readonly Builder $builder,
        private readonly int $ownJoins,
        private readonly ?BelongsToMany $pivot,
        private readonly array $values,
    ) {
        $this->model = $builder->getModel();
        $this->keysRows = new \WeakMap();
    }

    /**
     * Reads `$builder`'s rows keys first, where `$ownJoins` of its joins are the relation's own,
     * which never repeat a row ({@see joinsOf()} before the read adds its own).
     *
     * @param Builder<Model>                         $builder
     * @param BelongsToMany<Model, Model, *, *>|null $pivot
     */
    public static function of(Builder $builder, ?BelongsToMany $pivot = null, int $ownJoins = 0): self
    {
        return new self($builder, $ownJoins, $pivot, []);
    }

    /**
     * How many joins `$builder` makes.
     *
     * @param Builder<Model> $builder
     */
    public static function joinsOf(Builder $builder): int
    {
        return \count($builder->getQuery()->joins ?? []);
    }

    /**
     * This read, also selecting `$columns` of the model in the keys query, for a caller that
     * reads them off a keys row.
     *
     * @param list<string> $columns
     */
    public function selecting(array $columns): self
    {
        return new self($this->builder, $this->ownJoins, $this->pivot, \array_values(\array_unique([...$this->values, ...$columns])));
    }

    /**
     * Selects a pivot relation's join row with each related row of `$builder`, under a
     * `pivot_` alias, which {@see of()} given the relation hydrates onto the row.
     *
     * @param Builder<Model>                    $builder
     * @param BelongsToMany<Model, Model, *, *> $relation
     */
    public static function selectPivot(Builder $builder, BelongsToMany $relation): void
    {
        foreach (self::pivotColumns($relation) as $column) {
            $builder->addSelect($relation->getTable() . '.' . $column . ' as pivot_' . $column);
        }
    }

    /**
     * The rows of the read, `$offset` rows in and at most `$limit` of them.
     *
     * @return list<Model>
     */
    public function page(?int $offset = null, ?int $limit = null): array
    {
        $query = clone $this->builder;
        if ($offset !== null) {
            $query->offset($offset);
        }
        if ($limit !== null) {
            $query->limit($limit);
        }

        return $this->load($this->keys($query));
    }

    /**
     * Counts the read's rows, each repeated row once.
     */
    public function count(): int
    {
        $query = (clone $this->builder)->reorder();

        return $this->repeatsRows($query->getQuery())
            ? $query->distinct()->count($this->model->getQualifiedKeyName())
            : $query->count();
    }

    /**
     * Every row of the read in ascending key order, `$batch` keys at a time.
     *
     * @param positive-int $batch
     *
     * @return \Generator<int, Model, mixed, void>
     */
    public function eachByKey(int $batch): \Generator
    {
        $column = $this->model->getQualifiedKeyName();
        $last = null;
        do {
            $query = (clone $this->builder)->reorder($column)->limit($batch);
            if ($last !== null) {
                $query->where($column, '>', $last);
            }
            $keys = $this->keys($query);
            yield from $this->load($keys);
            $last = $keys !== [] ? StoredKey::keyOf($keys[\array_key_last($keys)]) : null;
        } while (\count($keys) === $batch && $last !== null);
    }

    /**
     * Reads `$eager`'s eager load keys first, or null for a relation whose keys rows can't be
     * partitioned onto their parents, which then loads as Eloquent loads it.
     *
     * @param Relation<Model, Model, *> $eager
     */
    public static function forRelation(Relation $eager): ?self
    {
        if (!$eager instanceof HasOneOrMany && !$eager instanceof HasOneOrManyThrough && !$eager instanceof BelongsToMany) {
            return null;
        }

        return new self($eager->getQuery(), \count($eager->getQuery()->getQuery()->joins ?? []), $eager instanceof BelongsToMany ? $eager : null, []);
    }

    /**
     * Eloquent's eager load of `$eager` for `$models`, keys first: the relation's query
     * partitions keys rows onto each parent, selecting the column it partitions by, then each
     * parent's `$method` relation holds the loaded rows in their place.
     *
     * @param Relation<Model, Model, *> $eager the relation {@see forRelation()} was given
     * @param list<Model>               $models
     *
     * @return list<Model>
     */
    public function match(Relation $eager, array $models, string $method): array
    {
        $eager->addEagerConstraints($models);
        $models = \array_values($eager->initRelation($models, $method));

        $query = $eager->getQuery();
        if ($eager instanceof HasOneOrMany) {
            $query->addSelect($eager->getQualifiedForeignKeyName());
        } elseif ($eager instanceof HasOneOrManyThrough) {
            $query->addSelect($eager->getQualifiedFirstKeyName() . ' as laravel_through_key');
        } elseif ($eager instanceof BelongsToMany) {
            self::selectPivot($query, $eager);
        }

        $related = $eager->getRelated();
        $rows = $related->newCollection($this->keys($query));
        EagerMatch::align($eager, $models, $rows);
        $eager->match($models, $rows, $method);

        $keys = [];
        foreach ($models as $model) {
            $matched = $model->getRelation($method);
            if ($matched instanceof EloquentCollection) {
                \array_push($keys, ...\array_values($matched->all()));
            }
        }
        $loaded = $this->loadByKey($keys);

        foreach ($models as $model) {
            $matched = $model->getRelation($method);
            if ($matched instanceof EloquentCollection) {
                $model->setRelation($method, $related->newCollection($this->inOrder(\array_values($matched->all()), $loaded)));
            }
        }

        return $models;
    }

    /**
     * The keys row `$row` was loaded for, which holds the values the keys query selected, or
     * `$row` itself when it wasn't loaded keys first.
     */
    public function keysRow(object $row): object
    {
        return $row instanceof Model ? $this->keysRows[$row] ?? $row : $row;
    }

    /**
     * Runs the keys query `$query` makes, each row hydrated as a model holding only what it
     * selected, with its join row when the read is over a pivot relation. No event fires and
     * no relation loads for these rows.
     *
     * @param Builder<Model> $query
     *
     * @return list<Model>
     */
    private function keys(Builder $query): array
    {
        $base = $query->getQuery();
        $kept = \array_values(\array_filter(
            $base->columns ?? [],
            fn(mixed $column): bool => !\in_array($column, ['*', $this->model->qualifyColumn('*')], true),
        ));
        $base->columns = [
            $this->model->getQualifiedKeyName(),
            ...\array_map(fn(string $column): string => $this->model->qualifyColumn($column), \array_values(\array_diff($this->values, [$this->model->getKeyName()]))),
            ...$kept,
        ];

        if ($base->groupLimit === null && $this->repeatsRows($base)) {
            $this->selectOrders($base);
            $base->distinct();
        }

        $rows = [];
        foreach ($query->toBase()->get() as $row) {
            $partial = $this->model->newInstance([], true);
            $partial->setRawAttributes((array) $row, true);
            if ($this->pivot !== null) {
                $this->hydratePivot($partial, $this->pivot);
            }
            $rows[] = $partial;
        }

        return $rows;
    }

    /**
     * The whole rows of `$keys`, in their order.
     *
     * @param list<Model> $keys
     *
     * @return list<Model>
     */
    private function load(array $keys): array
    {
        return $this->inOrder($keys, $this->loadByKey($keys));
    }

    /**
     * The whole rows of `$keys` by their comparable key, read `LOAD_CHUNK` keys at a time.
     *
     * @param list<Model> $keys
     *
     * @return array<string, Model>
     */
    private function loadByKey(array $keys): array
    {
        $distinct = [];
        foreach ($keys as $row) {
            $key = StoredKey::keyOf($row);
            $comparable = StoredKey::comparable($key);
            if ($comparable !== null) {
                $distinct[$comparable] = $key;
            }
        }

        $loaded = [];
        foreach (\array_chunk(\array_values($distinct), self::LOAD_CHUNK) as $chunk) {
            $query = $this->model->newQuery()
                ->withoutGlobalScopes($this->builder->removedScopes())
                ->setEagerLoads($this->builder->getEagerLoads())
                ->whereKey($chunk);
            foreach ($query->get() as $model) {
                $comparable = StoredKey::comparable(StoredKey::keyOf($model));
                if ($comparable !== null) {
                    $loaded[$comparable] = $model;
                }
            }
        }

        return $loaded;
    }

    /**
     * The loaded row of each keys row in `$keys`, in order, carrying the relations the keys row
     * holds (its join row) and the values it selected for a cursor. A row already placed, under
     * another parent or with another join row, is placed again as a copy.
     *
     * @param list<Model>          $keys
     * @param array<string, Model> $loaded
     *
     * @return list<Model>
     */
    private function inOrder(array $keys, array $loaded): array
    {
        $rows = [];
        foreach ($keys as $partial) {
            $comparable = StoredKey::comparable(StoredKey::keyOf($partial));
            $model = $comparable !== null ? $loaded[$comparable] ?? null : null;
            if ($model === null) {
                continue;
            }
            if (isset($this->keysRows[$model])) {
                $model = clone $model;
            }

            foreach ($partial->getRelations() as $name => $relation) {
                $model->setRelation($name, $relation);
            }
            $selected = \array_filter(
                $partial->getAttributes(),
                static fn(string $name): bool => \str_starts_with($name, self::SELECTED_PREFIX),
                \ARRAY_FILTER_USE_KEY,
            );
            if ($selected !== []) {
                $model->setRawAttributes($selected + $model->getAttributes(), true);
            }

            $this->keysRows[$model] = $partial;
            $rows[] = $model;
        }

        return $rows;
    }

    /**
     * Whether `$query` joins more than the read's relation does, so may repeat a row.
     */
    private function repeatsRows(QueryBuilder $query): bool
    {
        return \count($query->joins ?? []) > $this->ownJoins;
    }

    /**
     * Selects each of `$query`'s order expressions, which a distinct query must select to
     * order by them.
     */
    private function selectOrders(QueryBuilder $query): void
    {
        $grammar = $query->getGrammar();
        $bindings = $query->getRawBindings()['order'];
        foreach ($query->orders ?? [] as $position => $order) {
            $sql = match (true) {
                // A raw order carries its direction, which the selected expression leaves off.
                isset($order['sql']) && \is_string($order['sql']) => \preg_replace('/\s+(asc|desc)\s*$/i', '', $order['sql']) ?? $order['sql'],
                ($order['column'] ?? null) instanceof Expression => (string) $order['column']->getValue($grammar),
                \is_string($order['column'] ?? null) => $grammar->wrap($order['column']),
                default => null,
            };
            if ($sql === null) {
                continue;
            }

            $count = \substr_count($sql, '?');
            $query->selectSub($sql, 'jsonapi_order_' . $position);
            $query->addBinding(\array_splice($bindings, 0, $count), 'select');
        }
    }

    /**
     * Moves the `pivot_` columns {@see selectPivot()} selected into a join row set as
     * `$relation`'s pivot accessor, as `BelongsToMany::get()` does.
     *
     * @param BelongsToMany<Model, Model, *, *> $relation
     */
    private function hydratePivot(Model $row, BelongsToMany $relation): void
    {
        $raw = $row->getAttributes();
        $attributes = [];
        foreach (self::pivotColumns($relation) as $column) {
            $attributes[$column] = $raw['pivot_' . $column] ?? null;
            unset($raw['pivot_' . $column]);
        }

        $row->setRawAttributes($raw, true);
        $row->setRelation($relation->getPivotAccessor(), $relation->newExistingPivot($attributes));
    }

    /**
     * The join table's columns a pivot relation reads: both keys, a morph pivot's type and its
     * declared pivot columns.
     *
     * @param BelongsToMany<Model, Model, *, *> $relation
     *
     * @return list<string>
     */
    private static function pivotColumns(BelongsToMany $relation): array
    {
        return \array_values(\array_unique(\array_filter(
            [
                $relation->getForeignPivotKeyName(),
                $relation->getRelatedPivotKeyName(),
                $relation instanceof MorphToMany ? $relation->getMorphType() : null,
                ...$relation->getPivotColumns(),
            ],
            \is_string(...),
        )));
    }
}
