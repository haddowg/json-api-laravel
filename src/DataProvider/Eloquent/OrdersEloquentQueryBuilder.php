<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\DataProvider\Eloquent;

use haddowg\JsonApi\Resource\Sort\QueryKeysetSortInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A **self-applying** Eloquent sort: it builds the SQL expression its rows are ordered by, so
 * it needs no {@see EloquentSortArmInterface} to run, and a cursor page can order by it
 * without a per-row value of its own.
 *
 * The {@see EloquentSortHandler} asks it for its expression before the arm registry and
 * orders both kinds of page by that one expression, so they can't drift apart. An offset page
 * orders by `CASE WHEN (expr) IS NULL THEN 1 ELSE 0 END` and then the expression, so null is
 * the largest value in either direction, as on a cursor page. A cursor page runs it through
 * {@see EloquentKeyset}, which selects it and reads each boundary row's value back from the
 * query. A to-many's first page, windowed per parent through a foreign key or a pivot table,
 * selects it like any order term.
 *
 *     final readonly class TrackCount implements OrdersEloquentQueryBuilder
 *     {
 *         public function key(): string { return 'trackCount'; }
 *
 *         public function orderExpression(Builder $query, string $name): EloquentKeysetExpression
 *         {
 *             $albums = $query->getModel()->getTable();
 *
 *             return EloquentKeysetExpression::make(\sprintf(
 *                 'select count(*) from tracks as %1$s where %1$s.album_id = %2$s.id',
 *                 $name,
 *                 $albums,
 *             ));
 *         }
 *     }
 *
 * Two rules keep the expression correct wherever the provider puts it:
 *
 * - Qualify the outer row's columns with `$query->getModel()->getTable()`, never a bare
 *   column name. A pivot or windowed query joins other tables, where a bare `id` is
 *   ambiguous.
 * - Alias every table a subquery reads with `$name`, or a name built from it. A subquery over
 *   the model's own table, such as a count of a self-relation, would otherwise bind the
 *   outer table name to its own row and silently compare each row with itself.
 *
 * `$name` is `jsonapi_sortexpr_<n>`, unique within the query. Pass values through the
 * expression's bindings, never into the SQL. The provider wraps the expression in parentheses,
 * so a subquery needs none of its own.
 *
 * It is Eloquent-only. Core's in-memory sort handler refuses it with a `500` `UnsupportedSort`,
 * and `jsonapi:optimize` logs a warning for a type that declares it but another provider
 * serves.
 *
 * @template TModel of Model
 */
interface OrdersEloquentQueryBuilder extends QueryKeysetSortInterface
{
    /**
     * The expression this sort orders `$query`'s rows by, adding any join it needs, with its
     * tables aliased after `$name`. Called once per query. Its cursor value is always read
     * from the query.
     *
     * @param Builder<TModel> $query
     */
    public function orderExpression(Builder $query, string $name): EloquentKeysetExpression;
}
