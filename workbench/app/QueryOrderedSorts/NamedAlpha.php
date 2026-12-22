<?php

declare(strict_types=1);

namespace Workbench\App\QueryOrderedSorts;

use haddowg\JsonApiLaravel\DataProvider\Eloquent\AppliesToEloquentQueryBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * `filter[alpha]` keeps the team named alpha, through its own query fragment.
 *
 * @implements AppliesToEloquentQueryBuilder<Model>
 */
final readonly class NamedAlpha implements AppliesToEloquentQueryBuilder
{
    public function key(): string
    {
        return 'alpha';
    }

    public function constraints(): array
    {
        return [];
    }

    public function applyToQueryBuilder(Builder $query, mixed $value): void
    {
        $query->where($query->getModel()->qualifyColumn('name'), 'alpha');
    }
}
