<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\EloquentOnlyCriteria;

use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentKeysetExpression;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\OrdersEloquentQueryBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Orders a board's link rows by their position, from an expression it builds itself, under the
 * key of the pivot field it reads, the only key an identified relation's default order takes.
 *
 * @implements OrdersEloquentQueryBuilder<Model>
 */
final readonly class LinkRowPosition implements OrdersEloquentQueryBuilder
{
    public function key(): string
    {
        return 'position';
    }

    public function orderExpression(Builder $query, string $name): EloquentKeysetExpression
    {
        return EloquentKeysetExpression::make($query->getModel()->qualifyColumn('position'));
    }
}
