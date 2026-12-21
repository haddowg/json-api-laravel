<?php

declare(strict_types=1);

namespace Workbench\App\QueryOrderedSorts;

use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Pagination\PagePaginator;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Sort\SortDirective;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;

/**
 * a league's teams, read through the pivot table, ordered by {@see QueryTeamSort} expressions that bind a value or add a join, by page
 * number and by cursor: strong teams last by a bound expression, then by points, and by their
 * mentor's name, read through a join.
 */
#[AsJsonApiResource(readOnly: true)]
final class QueryOrderedCupResource extends AbstractResource
{
    public static string $type = 'scoreCups';

    public function fields(): array
    {
        return [
            Id::make(),
            BelongsToMany::make('strongTeams', 'scoreTeams')
                ->storedAs('teams')
                ->defaultSort(new SortDirective(new QueryTeamSort('strong'), false), new SortDirective(new QueryTeamSort('points'), false))
                ->paginate(PagePaginator::make()->withDefaultPerPage(2))
                ->withData(),
            BelongsToMany::make('strongCursor', 'scoreTeams')
                ->storedAs('teams')
                ->defaultSort(new SortDirective(new QueryTeamSort('strong'), false), new SortDirective(new QueryTeamSort('points'), false))
                ->paginate(CursorPaginator::make()->withDefaultSize(2))
                ->withData(),
            BelongsToMany::make('mentoredTeams', 'scoreTeams')
                ->storedAs('teams')
                ->defaultSort(new SortDirective(new QueryTeamSort('mentorName'), false))
                ->paginate(PagePaginator::make()->withDefaultPerPage(2))
                ->withData(),
            BelongsToMany::make('mentoredCursor', 'scoreTeams')
                ->storedAs('teams')
                ->defaultSort(new SortDirective(new QueryTeamSort('mentorName'), false))
                ->paginate(CursorPaginator::make()->withDefaultSize(2))
                ->withData(),
        ];
    }
}
