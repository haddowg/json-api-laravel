<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\DataProvider\Eloquent;

use haddowg\JsonApi\Resource\Sort\KeysetSortInterface;
use haddowg\JsonApi\Resource\Sort\QueryKeysetSortInterface;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApi\Resource\Sort\SortHandlerInterface;
use haddowg\JsonApi\Resource\Sort\SortInterface;
use haddowg\JsonApi\Resource\Sort\UnsupportedSort;
use haddowg\JsonApiLaravel\DataProvider\FilterPaths;
use haddowg\JsonApiLaravel\DataProvider\RelationCriteriaFactory;
use haddowg\JsonApiLaravel\DataProvider\ScopesFilterHopsInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany as EloquentBelongsToMany;
use Illuminate\Database\Eloquent\Relations\Relation as EloquentRelation;

/**
 * Executes a requested sort order against an Eloquent query {@see Builder}: the
 * directives arrive most significant first (one composite call) and
 * append as sequential `orderBy` terms, so the request's first `sort` field is the
 * primary key, as the spec requires. Any non-{@see SortByField} directive (a
 * computed/multi-column sort) has no generic SQL translation and raises
 * {@see UnsupportedSort} unless a registered {@see EloquentSortArmInterface} handles
 * it — the Eloquent half of the framework's extensible-handler seam.
 *
 * A {@see SortByField} declared with `->through()` orders by a correlated subselect per to-one
 * relation of its path, each built from the relation's own existence query over the related
 * model, so its global scopes apply, and the innermost selecting the leaf column. A relation
 * that holds nothing, a row a scope hides, and a relation a default order may not read through
 * all leave the subselect empty, so the row sorts as a null column does. On a cursor page the
 * level selects the subselect and the cursor reads its boundary value from the query.
 *
 * An {@see OrdersEloquentQueryBuilder} sort is asked for its expression before the arm
 * registry. An offset page orders by it with null as the largest value, the same two-part
 * `ORDER BY` {@see EloquentKeyset} gives a cursor page. Each such sort gets a name stem unique
 * within its query, `jsonapi_sortexpr_<n>`, to alias the tables it reads.
 *
 * @implements SortHandlerInterface<Builder<Model>>
 */
final class EloquentSortHandler implements SortHandlerInterface, ScopesFilterHopsInterface
{
    /**
     * Data-layer-specific remediation appended to the core {@see UnsupportedSort}
     * message when a custom sort reaches this handler with no arm to run it.
     */
    private const string ARM_HINT = 'To run a custom sort on the Eloquent provider, register an EloquentSortArmInterface on the EloquentDataProvider (constructor $sortArms).';

    /**
     * The remediation when a cursor page is ordered by a custom sort with no keyset arm.
     */
    private const string KEYSET_ARM_HINT = 'To order a cursor page by a custom sort on the Eloquent provider, its arm must implement EloquentKeysetSortArmInterface.';

    /**
     * @var list<EloquentSortArmInterface<Model>>
     */
    private readonly array $arms;

    /**
     * @var EloquentBelongsToMany<Model, Model, *, *>|null
     */
    private ?EloquentBelongsToMany $pivot = null;

    /**
     * Whether a `pivot.`-prefixed column names a column of the query's own model, the link row
     * an identified `MorphToMany` queries.
     */
    private bool $rows = false;

    /**
     * The paths the sorts being applied run with, which name the relations a default order
     * reads `null` through.
     */
    private ?FilterPaths $paths = null;

    /**
     * How many {@see OrdersEloquentQueryBuilder} sorts each query has named, shared by every
     * copy of every handler, since a query may pass through several.
     *
     * @var \WeakMap<\Illuminate\Database\Query\Builder, int>|null
     */
    private static ?\WeakMap $named = null;

    /**
     * @param iterable<EloquentSortArmInterface<Model>> $arms author arms for custom sort types, consulted in order
     */
    public function __construct(iterable $arms = [])
    {
        $this->arms = \is_array($arms) ? \array_values($arms) : \iterator_to_array($arms, false);
    }

    /**
     * A copy of this handler that resolves a `pivot.`-prefixed column to `$relation`'s join
     * table, for a query built off that `belongsToMany`.
     *
     * @param EloquentBelongsToMany<Model, Model, *, *> $relation
     */
    public function forPivot(EloquentBelongsToMany $relation): self
    {
        $handler = clone $this;
        $handler->pivot = $relation;

        return $handler;
    }

    /**
     * A copy of this handler that reads a `pivot.`-prefixed column off the query's own model,
     * for a query over an identified `MorphToMany`'s link rows.
     */
    public function forRows(): self
    {
        $handler = clone $this;
        $handler->rows = true;

        return $handler;
    }

    public function forPaths(FilterPaths $paths): static
    {
        $handler = clone $this;
        $handler->paths = $paths;

        return $handler;
    }

    public function apply(array $sorts, mixed $query): mixed
    {
        if (!$query instanceof Builder) {
            throw new \LogicException(\sprintf(
                'The %s expects a %s query; got %s.',
                self::class,
                Builder::class,
                \get_debug_type($query),
            ));
        }

        foreach ($sorts as $directive) {
            $sort = $directive->sort;
            if ($sort instanceof SortByField && $sort->through !== null) {
                $this->orderNullsLargest($query, $this->throughValue($sort, $query), $directive->descending);

                continue;
            }

            if ($sort instanceof SortByField) {
                $this->orderNullsLargest($query, $this->qualify($query, $sort->column), $directive->descending);

                continue;
            }

            if ($sort instanceof OrdersEloquentQueryBuilder) {
                $this->orderByExpression($sort, $query, $directive->descending ? 'DESC' : 'ASC');

                continue;
            }

            $this->applyArm($sort, $query, $directive->descending);
        }

        return $query;
    }

    /**
     * Orders `$query` by `$value`, a qualified column or a subquery, with null as the largest
     * value whatever the platform's own placement: first whether the value is null, then the
     * value, both in the directive's direction. The cursor keyset orders the same way, so
     * offset and cursor pages agree. The model's key is never null and orders by itself.
     *
     * @param Builder<Model>        $query
     * @param Builder<Model>|string $value
     */
    private function orderNullsLargest(Builder $query, Builder|string $value, bool $descending): void
    {
        $direction = $descending ? 'desc' : 'asc';
        if (\is_string($value) && $value === $query->getModel()->getQualifiedKeyName()) {
            $query->orderBy($value, $direction);

            return;
        }

        if (\is_string($value)) {
            $query->orderByRaw(\sprintf('CASE WHEN %s IS NULL THEN 1 ELSE 0 END %s', $query->getQuery()->getGrammar()->wrap($value), $direction));
            $query->orderBy($value, $direction);

            return;
        }

        $base = $value->toBase();
        $sql = '(' . $base->toSql() . ')';
        $query->orderByRaw(\sprintf('CASE WHEN %s IS NULL THEN 1 ELSE 0 END %s', $sql, $direction), $base->getBindings());
        $query->orderByRaw(\sprintf('%s %s', $sql, $direction), $base->getBindings());
    }

    /**
     * Orders `$query` by `$sort`'s expression with null as the largest value, as
     * {@see EloquentKeyset::orderBy()} orders a cursor page.
     *
     * @param OrdersEloquentQueryBuilder<Model> $sort
     * @param Builder<Model>                    $query
     */
    private function orderByExpression(OrdersEloquentQueryBuilder $sort, Builder $query, string $direction): void
    {
        $expression = $this->queryExpression($sort, $query);
        $sql = '(' . $expression->sql($query->getQuery()->getGrammar()) . ')';
        $query->orderByRaw(\sprintf('CASE WHEN %s IS NULL THEN 1 ELSE 0 END %s', $sql, $direction), $expression->bindings);
        $query->orderByRaw(\sprintf('%s %s', $sql, $direction), $expression->bindings);
    }

    /**
     * The expression `$sort` orders `$query`'s rows by, built under the next name stem free in
     * `$query`, `jsonapi_sortexpr_<n>`. Its cursor value is always read from the query.
     *
     * @param OrdersEloquentQueryBuilder<Model> $sort
     * @param Builder<Model>                    $query
     */
    private function queryExpression(OrdersEloquentQueryBuilder $sort, Builder $query): EloquentKeysetExpression
    {
        self::$named ??= new \WeakMap();
        $base = $query->getQuery();
        $index = self::$named[$base] ?? 0;
        self::$named[$base] = $index + 1;

        return KeysFirst::track($query, $sort, static fn(): EloquentKeysetExpression => $sort->orderExpression($query, 'jsonapi_sortexpr_' . $index))->valueFromQuery();
    }

    /**
     * Delegates a custom {@see SortInterface} to the first registered
     * {@see EloquentSortArmInterface} that supports it; {@see UnsupportedSort} when
     * none does.
     *
     * @param Builder<Model> $query
     */
    private function applyArm(SortInterface $sort, Builder $query, bool $descending): void
    {
        foreach ($this->arms as $arm) {
            if ($arm->supports($sort)) {
                KeysFirst::track($query, $arm, static fn() => $arm->apply($sort, $query, $descending));

                return;
            }
        }

        throw new UnsupportedSort($sort, self::ARM_HINT);
    }

    /**
     * Whether a cursor page can order by `$sort`: a field sort and an
     * {@see OrdersEloquentQueryBuilder} always, any other custom sort when the first arm
     * supporting it implements {@see EloquentKeysetSortArmInterface}.
     */
    public function keysCursorSort(SortInterface $sort): bool
    {
        if ($sort instanceof SortByField || $sort instanceof OrdersEloquentQueryBuilder) {
            return true;
        }

        foreach ($this->arms as $arm) {
            if ($arm->supports($sort)) {
                return $arm instanceof EloquentKeysetSortArmInterface;
            }
        }

        return false;
    }

    /**
     * The expression a custom sort orders a cursor page of `$query` by: an
     * {@see OrdersEloquentQueryBuilder}'s own, else the one from the first registered arm that
     * supports it; {@see UnsupportedSort} when that arm is not an
     * {@see EloquentKeysetSortArmInterface}, no arm supports the sort, or it is another
     * data layer's query expression.
     *
     * @param Builder<Model> $query
     */
    public function keysetExpression(KeysetSortInterface|QueryKeysetSortInterface $sort, Builder $query): EloquentKeysetExpression
    {
        if ($sort instanceof OrdersEloquentQueryBuilder) {
            return $this->queryExpression($sort, $query);
        }
        if (!$sort instanceof KeysetSortInterface) {
            throw new UnsupportedSort($sort, self::KEYSET_ARM_HINT);
        }

        if ($sort instanceof SortByField && $sort->through !== null) {
            $value = $this->throughValue($sort, $query);
            if (\is_string($value)) {
                return EloquentKeysetExpression::make($query->getQuery()->getGrammar()->wrap($value))->valueFromQuery();
            }
            $value = $value->toBase();

            // The boundary row's value is the one the scoped subselect reached, so the cursor
            // reads it from the query rather than walking the model's relations.
            return EloquentKeysetExpression::make($value->toSql(), $value->getBindings())->valueFromQuery();
        }

        foreach ($this->arms as $arm) {
            if ($arm->supports($sort)) {
                if (!$arm instanceof EloquentKeysetSortArmInterface) {
                    break;
                }

                return KeysFirst::track($query, $arm, static fn(): EloquentKeysetExpression => $arm->keysetExpression($sort, $query));
            }
        }

        throw new UnsupportedSort($sort, self::KEYSET_ARM_HINT);
    }

    /**
     * The correlated subselect reading `$sort`'s leaf through each to-one relation of its
     * resolved path off `$query`'s model: one existence query per relation, from the related
     * model's own query so its global scopes apply, the innermost selecting the leaf column
     * and each outer one selecting the next, one row each.
     *
     * A path starting with `pivot` reads the pivot row the relation's query joined, so it
     * runs only on a pivot relation's query, whichever alias the query is asked on: ending
     * there, it orders by the join table's column, and going on, the first subselect is the
     * pivot model's relation correlated to that row. A `pivot` anywhere else follows a
     * to-many, which core refuses for a sort.
     *
     * @param Builder<Model> $query
     *
     * @return Builder<Model>|string the subselect, or the join table's qualified column
     */
    private function throughValue(SortByField $sort, Builder $query): Builder|string
    {
        $leaf = $sort->atLeaf();
        $path = $sort->resolvedThrough();
        \assert($path !== null);

        $parent = $query;
        $model = $query->getModel();
        $hops = $path->hops;
        if ($path->startsWithPivot()) {
            if ($this->pivot === null) {
                throw new \LogicException(\sprintf('Sort "%s" reaches through "%s", which starts at the pivot row of the relation it runs under, but it runs on a query that joins no pivot row.', $sort->key(), $path->path));
            }
            $under = \array_shift($hops);
            $model = $this->pivot->newPivot();
            /** @var Builder<Model> $parent */
            $parent = $model->newQueryWithoutRelationships();
            if ($this->paths?->refuses($under->relation) === true) {
                // Reads null, as a relation the caller may not read through does.
                return $parent->selectRaw('NULL')->whereRaw('1 = 0')->limit(1);
            }
            if ($hops === []) {
                return $this->pivot->getTable() . '.' . $leaf->column;
            }
        }

        $subqueries = [];
        foreach ($hops as $hop) {
            if ($hop->pivot) {
                throw new \LogicException(\sprintf('Sort "%s" reaches through "%s", whose pivot row a sort can read only at the start of its path.', $sort->key(), $path->path));
            }
            $method = $hop->storage();
            $relation = \method_exists($model, $method) ? $model->{$method}() : null;
            if (!$relation instanceof EloquentRelation) {
                throw new \LogicException(\sprintf('Sort "%s" reaches through "%s", but "%s" is not a relation of %s.', $sort->key(), $path->path, $method, $model::class));
            }

            /** @var Builder<Model> $related */
            $related = $relation->getRelated()->newQuery();
            /** @var Builder<Model> $subquery */
            $subquery = $relation->getRelationExistenceQuery($related, $parent);
            if ($this->paths?->refuses($hop->relation) === true) {
                $subquery->whereRaw('1 = 0');
            }

            $subqueries[] = $subquery;
            $parent = $subquery;
            $model = $subquery->getModel();
        }

        $value = null;
        foreach (\array_reverse($subqueries) as $subquery) {
            $subquery->getQuery()->select([]);
            $value === null
                ? $subquery->select($subquery->getModel()->qualifyColumn($leaf->column))
                : $subquery->selectSub($value, 'jsonapi_through');
            $value = $subquery->limit(1);
        }
        \assert($value !== null);

        return $value;
    }

    /**
     * The table-qualified sort column, validated as an identifier path and qualified
     * against the query's model table.
     *
     * @param Builder<Model> $query
     */
    private function qualify(Builder $query, string $column): string
    {
        if (\preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)*$/', $column) !== 1) {
            throw new \LogicException(\sprintf('"%s" is not a valid column path.', $column));
        }

        $column = $this->rowColumn($column);
        if ($this->pivot !== null && \str_starts_with($column, RelationCriteriaFactory::PIVOT_PREFIX)) {
            return $this->pivot->getTable() . '.' . \substr($column, \strlen(RelationCriteriaFactory::PIVOT_PREFIX));
        }

        return $query->getModel()->qualifyColumn($column);
    }

    /**
     * `$column` with its `pivot.` prefix stripped when it names a link row's own column.
     */
    private function rowColumn(string $column): string
    {
        return $this->rows && \str_starts_with($column, RelationCriteriaFactory::PIVOT_PREFIX)
            ? \substr($column, \strlen(RelationCriteriaFactory::PIVOT_PREFIX))
            : $column;
    }
}
