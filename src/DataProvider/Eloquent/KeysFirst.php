<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\DataProvider\Eloquent;

use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApi\Pagination\OffsetWindow;
use haddowg\JsonApi\Pagination\WindowInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\Relations\HasOneOrManyThrough;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Query\JoinClause;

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
final class KeysFirst extends RelationWindow
{
    /**
     * The most keys one load query names.
     */
    public const int LOAD_CHUNK = 1000;

    /**
     * The aliases a read over a whole link row selects the model's key and the values read off
     * a keys row under, since the row may have columns of the same names.
     */
    private const string ROW_KEY = 'jsonapi_owner_key';

    private const string ROW_VALUE = 'jsonapi_owner_value_';

    private readonly Model $model;

    /**
     * The keys row each loaded model was placed for, so a row placed again is a copy.
     *
     * @var \WeakMap<Model, Model>
     */
    private \WeakMap $keysRows;

    /**
     * The pivot relation's join table columns and its pivot accessor, once a keys row needs them.
     *
     * @var array{list<string>, string}|null
     */
    private ?array $pivotShape = null;

    /**
     * The joins that never repeat a row: a relation's own, and those of an arm that declared so.
     *
     * @var \WeakMap<JoinClause, true>|null
     */
    private static ?\WeakMap $unrepeatingJoins = null;

    private static ?\ReflectionProperty $scopes = null;

    /**
     * @param Builder<Model>                         $builder the read's query, filtered and ordered
     * @param BelongsToMany<Model, Model, *, *>|null $pivot   the relation whose join row each row carries
     * @param list<string>                           $values  the model's columns the caller reads off a keys row
     */
    private function __construct(
        private readonly Builder $builder,
        private readonly ?BelongsToMany $pivot,
        private readonly array $values,
    ) {
        $this->model = $builder->getModel();
        $this->keysRows = new \WeakMap();
    }

    /**
     * Reads `$builder`'s rows keys first.
     *
     * @param Builder<Model>                         $builder
     * @param BelongsToMany<Model, Model, *, *>|null $pivot
     */
    public static function of(Builder $builder, ?BelongsToMany $pivot = null): self
    {
        return new self($builder, $pivot, []);
    }

    /**
     * Notes the joins `$builder` makes so far, its relation's own, as never repeating a row.
     *
     * @param Builder<Model> $builder
     */
    public static function ownJoins(Builder $builder): void
    {
        self::unrepeating($builder, 0);
    }

    /**
     * Runs `$apply`, which applies `$arm` to `$query`, noting the joins it adds as never
     * repeating a row when `$arm` implements {@see JoinsWithoutRepeatingRows}.
     *
     * @template T
     *
     * @param Builder<Model> $query
     * @param \Closure(): T  $apply
     *
     * @return T
     */
    public static function track(Builder $query, object $arm, \Closure $apply): mixed
    {
        $before = self::joinsOf($query);
        $result = $apply();
        if ($arm instanceof JoinsWithoutRepeatingRows) {
            self::unrepeating($query, $before);
        }

        return $result;
    }

    /**
     * How many joins `$builder` makes.
     *
     * @param Builder<Model> $builder
     */
    private static function joinsOf(Builder $builder): int
    {
        return \count($builder->getQuery()->joins ?? []);
    }

    /**
     * Notes `$query`'s joins past its first `$from` as never repeating a row.
     *
     * @param Builder<Model> $query
     */
    private static function unrepeating(Builder $query, int $from): void
    {
        self::$unrepeatingJoins ??= new \WeakMap();
        foreach (\array_slice($query->getQuery()->joins ?? [], $from) as $join) {
            self::$unrepeatingJoins[$join] = true;
        }
    }

    /**
     * This read, also selecting `$columns` of the model in the keys query, for a caller that
     * reads them off a keys row.
     *
     * @param list<string> $columns
     */
    public function selecting(array $columns): self
    {
        return new self($this->builder, $this->pivot, \array_values(\array_unique([...$this->values, ...$columns])));
    }

    /**
     * Selects a pivot relation's join row with each related row of `$builder`, under a
     * `pivot_` alias, which {@see of()} given the relation hydrates onto the row. An inverse
     * relation's is its whole link row, which its model may read any column of.
     *
     * @param Builder<Model>                    $builder
     * @param BelongsToMany<Model, Model, *, *> $relation
     */
    public static function selectPivot(Builder $builder, BelongsToMany $relation): void
    {
        if ($relation instanceof InverseLinkRowRelation) {
            $builder->addSelect($relation->getTable() . '.*');

            return;
        }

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
        return $this->load($this->keyRows($offset, $limit));
    }

    /**
     * The rows of a count-free page, `$offset` rows in and at most `$limit` of them, and
     * whether a further page follows. The keys query reads one key past the page, so a row
     * gone by the time the page loads leaves the page short without hiding a further page.
     *
     * @return array{list<Model>, bool}
     */
    public function probe(?int $offset, int $limit): array
    {
        [$keys, $hasMore] = $this->probeKeys($offset, $limit);

        return [$this->load($keys), $hasMore];
    }

    /**
     * The keys rows of a count-free page, `$offset` rows in and at most `$limit` of them, and
     * whether a further page follows, read one key past the page.
     *
     * @return array{list<Model>, bool}
     */
    public function probeKeys(?int $offset, int $limit): array
    {
        $keys = $this->keyRows($offset, $limit + 1);
        $hasMore = \count($keys) > $limit;

        return [$hasMore ? \array_slice($keys, 0, $limit) : $keys, $hasMore];
    }

    /**
     * The read's rows for `$window`, mapped through `$map`: every row with no window, an
     * offset page counted by {@see count()}, or a count-free page whose further page the keys
     * query proves before only the page's rows load.
     *
     * @template T of object
     *
     * @param (\Closure(list<Model>): list<T>)|null $map the items the loaded rows render as, the rows themselves by default
     *
     * @return ($map is null ? CollectionResult<Model> : CollectionResult<T>)
     */
    public function collection(?WindowInterface $window, bool $countable, ?\Closure $map = null): CollectionResult
    {
        return $map === null
            ? $this->mapped($window, $countable, static fn(array $rows): array => $rows)
            : $this->mapped($window, $countable, $map);
    }

    /**
     * @template T of object
     *
     * @param \Closure(list<Model>): list<T> $map
     *
     * @return CollectionResult<T>
     */
    private function mapped(?WindowInterface $window, bool $countable, \Closure $map): CollectionResult
    {
        if ($window === null) {
            return new CollectionResult($map($this->page()));
        }
        if (!$window instanceof OffsetWindow) {
            throw new \LogicException(\sprintf('A keys-first read can only execute a %s pagination window; got %s.', OffsetWindow::class, \get_debug_type($window)));
        }
        if (!$countable) {
            [$rows, $hasMore] = $this->probe($window->offset, $window->limit);

            return new CollectionResult($map($rows), total: null, windowed: true, hasMore: $hasMore);
        }

        $total = $this->count();

        return new CollectionResult($map($this->page($window->offset, $window->limit)), $total, windowed: true);
    }

    /**
     * The keys rows of the read, `$offset` rows in and at most `$limit` of them, which
     * {@see loadPartitions()} loads.
     *
     * @return list<Model>
     */
    public function keyRows(?int $offset = null, ?int $limit = null): array
    {
        $query = clone $this->builder;
        if ($offset !== null) {
            $query->offset($offset);
        }
        if ($limit !== null) {
            $query->limit($limit);
        }

        return $this->keys($query);
    }

    /**
     * The whole rows of each partition of keys rows, read in one load, each in its order.
     *
     * @template TKey of array-key
     *
     * @param array<TKey, list<Model>> $partitions
     *
     * @return array<TKey, list<Model>>
     */
    public function loadPartitions(array $partitions): array
    {
        $comparables = [];
        $distinct = [];
        foreach ($partitions as $position => $keys) {
            $comparables[$position] = [];
            foreach ($keys as $row) {
                $key = StoredKey::keyOf($row);
                $comparable = $comparables[$position][] = StoredKey::comparable($key);
                if ($comparable !== null) {
                    $distinct[$comparable] = $key;
                }
            }
        }

        $loaded = $this->loadByKey(\array_values($distinct));

        $rows = [];
        foreach ($partitions as $position => $keys) {
            $rows[$position] = $this->inOrder($keys, $comparables[$position], $loaded);
        }

        return $rows;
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

        self::ownJoins($eager->getQuery());

        return new self($eager->getQuery(), $eager instanceof BelongsToMany ? $eager : null, []);
    }

    /**
     * Eloquent's eager load of `$eager` for `$models`, keys first: the relation's query
     * partitions keys rows onto each parent, selecting the column it partitions by, then each
     * parent's `$method` relation holds the loaded rows in their place. With a `$limit`, each
     * parent keeps its first `$limit` keys rows, and {@see keysCount()} says how many it read.
     * With `$rows`, each parent's keys rows are numbered after any `DISTINCT` and cut to rows
     * `$offset + 1` to `$offset + $rows`, and when `$counted` {@see keysTotal()} holds each
     * parent's count.
     *
     * @param Relation<Model, Model, *> $eager the relation {@see forRelation()} was given
     * @param list<Model>               $models
     *
     * @return list<Model>
     */
    public function match(Relation $eager, array $models, string $method, ?int $limit = null, ?int $rows = null, int $offset = 0, bool $counted = false): array
    {
        $related = $eager->getRelated();
        $models = EagerMatch::run($eager, $models, $method, function () use ($eager, $related, $rows, $offset, $counted): EloquentCollection {
            $query = $eager->getQuery();
            if ($eager instanceof HasOneOrMany) {
                $query->addSelect($eager->getQualifiedForeignKeyName());
            } elseif ($eager instanceof HasOneOrManyThrough) {
                $query->addSelect($eager->getQualifiedFirstKeyName() . ' as laravel_through_key');
            } elseif ($eager instanceof BelongsToMany) {
                self::selectPivot($query, $eager);
            }

            $window = null;
            if ($rows !== null) {
                $partition = match (true) {
                    $eager instanceof InverseLinkRowRelation => $eager->partition(),
                    $eager instanceof HasOneOrMany => $eager->getQualifiedForeignKeyName(),
                    $eager instanceof HasOneOrManyThrough => $eager->getQualifiedFirstKeyName(),
                    $eager instanceof BelongsToMany => $eager->getQualifiedForeignPivotKeyName(),
                    default => throw new \LogicException(\sprintf('%s has no column to partition its rows by.', $eager::class)),
                };
                $window = ['partition' => $partition, 'offset' => $offset, 'rows' => $rows, 'counted' => $counted];
            }

            return $related->newCollection($this->keys($query, $window));
        });

        $partitions = [];
        foreach ($models as $position => $model) {
            $matched = $model->getRelation($method);
            if ($matched instanceof EloquentCollection) {
                $keys = \array_values($matched->all());
                $partitions[$position] = $limit !== null ? \array_slice($keys, 0, $limit) : $keys;
                $this->keep($model, $partitions[$position], \count($keys), $keys !== [] ? self::total($keys[0]) : 0);
            }
        }

        foreach ($this->loadPartitions($partitions) as $position => $rows) {
            $models[$position]->setRelation($method, $related->newCollection($rows));
        }

        return $models;
    }

    /**
     * The rows of each parent's window of the read, keyed by the stored value `$partition`
     * selects: rows `$offset + 1` to `$offset + $rows` after any `DISTINCT`, each holding its
     * parent's row count in `jsonapi_total` when `$counted`.
     *
     * @param Expression<float|int|literal-string>|string $partition
     *
     * @return list<Model>
     */
    public function windowRows(string|Expression $partition, int $offset, int $rows, bool $counted): array
    {
        return $this->keys(clone $this->builder, ['partition' => $partition, 'offset' => $offset, 'rows' => $rows, 'counted' => $counted]);
    }

    /**
     * The row count a counted window read with `$row`.
     */
    public static function total(Model $row): int
    {
        $total = $row->getAttributes()['jsonapi_total'] ?? 0;

        return \is_numeric($total) ? (int) $total : 0;
    }

    /**
     * Runs the keys query `$query` makes, each row hydrated as a model holding only what it
     * selected, with its join row when the read is over a pivot relation. No event fires and
     * no relation loads for these rows. Given a `$window`, each parent's rows are numbered
     * after any `DISTINCT` applies and cut to the window.
     *
     * @param Builder<Model>                                                                  $query
     * @param array{partition: Expression<float|int|literal-string>|string, offset: int, rows: int, counted: bool}|null $window
     *
     * @return list<Model>
     */
    private function keys(Builder $query, ?array $window = null): array
    {
        $base = $query->toBase();
        $this->selectKeys($base);

        // A key-only select may read an index other than the one the whole rows would, so an
        // unordered read is ordered by key, and rows a sort leaves tied are ordered by key
        // after it, keeping pages stable.
        if ($base->groupLimit === null && !$this->endsOnKey($base)) {
            $base->orderBy($this->model->getQualifiedKeyName());
        }

        if ($window !== null) {
            $base = $this->window($base, $window['partition'], $window['offset'], $window['rows'], $window['counted']);
        } elseif ($base->groupLimit === null && $this->repeatsRows($base) && $this->orderBySelected($base)) {
            $base->distinct();
        }

        $rows = [];
        foreach ($base->get() as $row) {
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
     * Whether `$query`'s order ends on the model's key, so no two rows tie.
     */
    private function endsOnKey(QueryBuilder $query): bool
    {
        $orders = $query->orders ?? [];
        $last = $orders !== [] ? $orders[\array_key_last($orders)] : null;
        $column = \is_array($last) ? $last['column'] ?? null : null;

        return \in_array($column, [$this->model->getQualifiedKeyName(), $this->model->getKeyName()], true);
    }

    /**
     * Narrows `$query`'s select to the key, the values the caller reads off a keys row, and
     * what the read selected besides the model's columns: a join row, a cursor's selected
     * values. A subquery select such as a `withCount()` aggregate stays off unless the read
     * orders or filters by it, since the load query selects it.
     */
    private function selectKeys(QueryBuilder $query): void
    {
        $grammar = $query->getGrammar();
        $referenced = '';
        foreach ([...$query->orders ?? [], ...$query->havings ?? []] as $clause) {
            foreach (['column', 'sql'] as $part) {
                $value = $clause[$part] ?? null;
                $referenced .= ' ' . ($value instanceof Expression ? (string) $value->getValue($grammar) : (\is_string($value) ? $value : ''));
            }
        }

        $wholeRow = $this->pivot instanceof InverseLinkRowRelation;
        $columns = [
            $this->model->getQualifiedKeyName() . ($wholeRow ? ' as ' . self::ROW_KEY : ''),
            ...\array_map(
                fn(string $column): string => $this->model->qualifyColumn($column) . ($wholeRow ? ' as ' . self::ROW_VALUE . $column : ''),
                \array_values(\array_diff($this->values, [$this->model->getKeyName()])),
            ),
        ];
        $bindings = $query->getRawBindings()['select'];
        $kept = [];
        foreach ($query->columns ?? [] as $column) {
            if (\in_array($column, ['*', $this->model->qualifyColumn('*')], true)) {
                continue;
            }
            if ($column instanceof Expression) {
                $sql = (string) $column->getValue($grammar);
                $own = \array_splice($bindings, 0, \substr_count($sql, '?'));
                $alias = \preg_match('/\bas\s+[`"\[]?(\w+)[`"\]]?\s*$/i', $sql, $match) === 1 ? $match[1] : null;
                if ($alias !== null && !\str_starts_with($alias, 'jsonapi_') && !\str_contains($referenced, $alias)) {
                    continue;
                }
                \array_push($kept, ...$own);
            }
            if (!\in_array($column, $columns, true)) {
                $columns[] = $column;
            }
        }

        $query->columns = $columns;
        $query->setBindings([...$kept, ...$bindings], 'select');
    }

    /**
     * `$query` numbered per parent and cut to the window: an inner query selecting the keys,
     * the parent `$partition` names and the order values, distinct when an arm's join may repeat
     * a row, numbered by `ROW_NUMBER() OVER (PARTITION BY ...)` and, when `$counted`, counted
     * by `COUNT(*) OVER` into `jsonapi_total`, then bounded to rows `$offset + 1` to
     * `$offset + $rows` of each parent.
     *
     * @param Expression<float|int|literal-string>|string $partition
     */
    private function window(QueryBuilder $query, string|Expression $partition, int $offset, int $rows, bool $counted): QueryBuilder
    {
        $grammar = $query->getGrammar();
        $query->selectSub($partition instanceof Expression ? (string) $partition->getValue($grammar) : $grammar->wrap($partition), 'jsonapi_parent');

        if (!$this->orderBySelected($query)) {
            // An order this can't restate keeps Eloquent's own window, numbered before any
            // distinct would apply.
            if ($offset > 0) {
                $query->offset($offset);
            }

            $query->groupLimit($rows, $partition);

            return $query;
        }

        if ($this->repeatsRows($query)) {
            $query->distinct();
        }
        $orders = \implode(', ', \array_map(
            static fn(array $order): string => $grammar->wrap('jsonapi_keys.' . $order['column']) . ' ' . $order['direction'],
            $query->orders ?? [],
        ));
        $query->orders = null;

        $over = 'partition by ' . $grammar->wrap('jsonapi_keys.jsonapi_parent');
        $numbered = $query->newQuery()->fromSub($query, 'jsonapi_keys')->select('jsonapi_keys.*')
            ->selectSub('row_number() over (' . $over . ' order by ' . $orders . ')', 'jsonapi_row');
        if ($counted) {
            $numbered->selectSub('count(*) over (' . $over . ')', 'jsonapi_total');
        }

        return $query->newQuery()->fromSub($numbered, 'jsonapi_window')
            ->where('jsonapi_row', '>', new Expression($offset))
            ->where('jsonapi_row', '<=', new Expression($offset + $rows))
            ->orderBy('jsonapi_row');
    }

    /**
     * The whole rows of `$keys`, in their order.
     *
     * @param list<Model> $keys
     *
     * @return list<Model>
     */
    public function load(array $keys): array
    {
        return $this->loadPartitions([$keys])[0];
    }

    /**
     * The whole rows of the distinct stored `$keys` by their comparable key, read `LOAD_CHUNK`
     * keys at a time.
     *
     * @param list<mixed> $keys
     *
     * @return array<string, Model>
     */
    private function loadByKey(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        $loaded = [];
        $base = $this->loadQuery();
        foreach (\array_chunk($keys, self::LOAD_CHUNK) as $chunk) {
            $query = (clone $base)->whereKey($chunk);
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
     * A query of the model under the global scopes the read applies, a relation method's
     * added and removed ones included, with the read's eager loads.
     *
     * @return Builder<Model>
     */
    private function loadQuery(): Builder
    {
        $query = $this->model->newQueryWithoutScopes()->setEagerLoads($this->builder->getEagerLoads());
        self::$scopes ??= new \ReflectionProperty(Builder::class, 'scopes');
        $scopes = self::$scopes->getValue($this->builder);
        foreach (\is_array($scopes) ? $scopes : [] as $identifier => $scope) {
            if (\is_string($identifier) && ($scope instanceof Scope || $scope instanceof \Closure)) {
                $query->withGlobalScope($identifier, $scope);
            }
        }

        return $query;
    }

    /**
     * The loaded row of each keys row in `$keys`, in order, carrying the relations the keys row
     * holds (its join row). A row already placed, under
     * another parent or with another join row, is placed again as a copy. Outside a pivot
     * relation a key repeated in `$keys`, which an arm's join used in the order can repeat, is
     * placed once, where it first appears.
     *
     * @param list<Model>          $keys
     * @param list<string|null>    $comparables each keys row's comparable key
     * @param array<string, Model> $loaded
     *
     * @return list<Model>
     */
    private function inOrder(array $keys, array $comparables, array $loaded): array
    {
        $rows = [];
        $placed = [];
        foreach ($keys as $index => $partial) {
            $comparable = $comparables[$index];
            $model = $comparable !== null ? $loaded[$comparable] ?? null : null;
            if ($model === null || ($this->pivot === null && isset($placed[$comparable]))) {
                continue;
            }
            $placed[$comparable] = true;
            if (isset($this->keysRows[$model])) {
                $model = clone $model;
            }

            foreach ($partial->getRelations() as $name => $relation) {
                $model->setRelation($name, $relation);
            }

            $this->keysRows[$model] = $partial;
            $rows[] = $model;
        }

        return $rows;
    }

    /**
     * Whether `$query` makes a join beyond its relation's own that no arm declared
     * {@see JoinsWithoutRepeatingRows}, so may repeat a row.
     */
    private function repeatsRows(QueryBuilder $query): bool
    {
        foreach ($query->joins ?? [] as $join) {
            if (!isset(self::$unrepeatingJoins[$join])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Selects each of `$query`'s order expressions under an alias and orders by the aliases,
     * which a distinct query needs: it may order only by what it selects, and an expression
     * with bindings repeated in the order would not match its selected copy on PostgreSQL.
     * False, changing nothing, when an order has a shape this can't restate.
     */
    private function orderBySelected(QueryBuilder $query): bool
    {
        $grammar = $query->getGrammar();
        $terms = [];
        foreach ($query->orders ?? [] as $order) {
            if (isset($order['sql']) && \is_string($order['sql'])) {
                // A raw order carries its direction, which the selected expression leaves off.
                $direction = \preg_match('/\s+(asc|desc)\s*$/i', $order['sql'], $match) === 1 ? \strtolower($match[1]) : 'asc';
                $terms[] = [\preg_replace('/\s+(asc|desc)\s*$/i', '', $order['sql']) ?? $order['sql'], $direction];
            } elseif (($order['column'] ?? null) instanceof Expression) {
                $terms[] = [(string) $order['column']->getValue($grammar), $order['direction'] ?? 'asc'];
            } elseif (\is_string($order['column'] ?? null)) {
                $terms[] = [$grammar->wrap($order['column']), $order['direction'] ?? 'asc'];
            } else {
                // An order this can't restate stays as it is, selected or not.
                return false;
            }
        }

        $bindings = $query->getRawBindings()['order'];
        $orders = [];
        foreach ($terms as $position => [$sql, $direction]) {
            $alias = 'jsonapi_order_' . $position;
            $query->selectSub($sql, $alias);
            $query->addBinding(\array_splice($bindings, 0, \substr_count($sql, '?')), 'select');
            $orders[] = ['column' => $alias, 'direction' => \strtolower((string) $direction) === 'desc' ? 'desc' : 'asc'];
        }

        $query->orders = $orders;
        $query->setBindings([], 'order');

        return true;
    }

    /**
     * Moves the `pivot_` columns {@see selectPivot()} selected into a join row set as
     * `$relation`'s pivot accessor, as `BelongsToMany::get()` does.
     *
     * @param BelongsToMany<Model, Model, *, *> $relation
     */
    private function hydratePivot(Model $row, BelongsToMany $relation): void
    {
        if ($relation instanceof InverseLinkRowRelation) {
            $this->hydrateLinkRow($row, $relation);

            return;
        }

        [$columns, $accessor] = $this->pivotShape ??= [self::pivotColumns($relation), $relation->getPivotAccessor()];
        $raw = $row->getAttributes();
        $attributes = [];
        foreach ($columns as $column) {
            $attributes[$column] = $raw['pivot_' . $column] ?? null;
            unset($raw['pivot_' . $column]);
        }

        $row->setRawAttributes($raw, true);
        $row->setRelation($accessor, $relation->newExistingPivot($attributes));
    }

    /**
     * Moves the link row {@see selectPivot()} selected into `$relation`'s pivot, leaving `$row`
     * the key, the values and the `jsonapi_` columns the read added.
     */
    private function hydrateLinkRow(Model $row, InverseLinkRowRelation $relation): void
    {
        $own = [];
        $held = [];
        foreach ($row->getAttributes() as $column => $value) {
            if ($column === self::ROW_KEY) {
                $own[$this->model->getKeyName()] = $value;
            } elseif (\str_starts_with($column, self::ROW_VALUE)) {
                $own[\substr($column, \strlen(self::ROW_VALUE))] = $value;
            } elseif (\str_starts_with($column, 'jsonapi_') || \str_starts_with($column, 'laravel_')) {
                $own[$column] = $value;
            } else {
                $held[$column] = $value;
            }
        }

        $row->setRawAttributes($own, true);
        $row->setRelation($relation->getPivotAccessor(), $relation->newExistingPivot($held));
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
