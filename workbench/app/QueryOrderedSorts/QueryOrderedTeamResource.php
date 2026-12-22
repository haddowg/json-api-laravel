<?php

declare(strict_types=1);

namespace Workbench\App\QueryOrderedSorts;

use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Pagination\PagePaginator;
use haddowg\JsonApi\Pagination\PaginatorInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApi\Resource\Sort\SortDirective;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;

/**
 * The `scoreTeams` resource ordered by {@see QueryTeamSort} expressions. `pupils` is the
 * teams a team mentors, read through the team's own table, most mentoring first.
 * `mentorLabel` orders by the mentor's name through the `mentor` relation, as `mentorName`
 * does through a join.
 */
#[AsJsonApiResource(readOnly: true)]
final class QueryOrderedTeamResource extends AbstractResource
{
    public static string $type = 'scoreTeams';

    public function fields(): array
    {
        return [
            Id::make()->sortable(),
            Str::make('name')->sortable(),
            BelongsTo::make('mentor', 'scoreTeams')->nullable(),
            HasMany::make('pupils', 'scoreTeams')
                ->defaultSort(new SortDirective(new QueryTeamSort('pupilCount'), true))
                ->paginate(PagePaginator::make()->withDefaultPerPage(2))
                ->withData(),
        ];
    }

    public function sorts(): array
    {
        return [
            ...\array_map(static fn(string $key): QueryTeamSort => new QueryTeamSort($key), ['topScore', 'tier', 'points', 'label', 'strong', 'pupilCount', 'mentorName']),
            SortByField::make('mentorLabel', 'name')->through('mentor'),
        ];
    }

    public function filters(): array
    {
        return [new NamedAlpha()];
    }

    public function pagination(?PaginatorInterface $serverDefault): PaginatorInterface
    {
        return CursorPaginator::make()->withDefaultSize(2);
    }
}
