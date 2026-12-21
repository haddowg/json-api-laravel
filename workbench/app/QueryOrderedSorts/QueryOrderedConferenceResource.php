<?php

declare(strict_types=1);

namespace Workbench\App\QueryOrderedSorts;

use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Pagination\PagePaginator;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Sort\SortDirective;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;

/**
 * a division's teams, read through their foreign key, ordered by {@see QueryTeamSort} expressions that bind a value or add a join, by page
 * number and by cursor: strong teams last by a bound expression, then by points, and by their
 * mentor's name, read through a join.
 */
#[AsJsonApiResource(readOnly: true)]
final class QueryOrderedConferenceResource extends AbstractResource
{
    public static string $type = 'scoreConferences';

    public function fields(): array
    {
        return [
            Id::make(),
            HasMany::make('strongTeams', 'scoreTeams')
                ->storedAs('teams')
                ->defaultSort(new SortDirective(new QueryTeamSort('strong'), false), new SortDirective(new QueryTeamSort('points'), false))
                ->paginate(PagePaginator::make()->withDefaultPerPage(2))
                ->withData(),
            HasMany::make('strongCursor', 'scoreTeams')
                ->storedAs('teams')
                ->defaultSort(new SortDirective(new QueryTeamSort('strong'), false), new SortDirective(new QueryTeamSort('points'), false))
                ->paginate(CursorPaginator::make()->withDefaultSize(2))
                ->withData(),
            HasMany::make('mentoredTeams', 'scoreTeams')
                ->storedAs('teams')
                ->defaultSort(new SortDirective(new QueryTeamSort('mentorName'), false))
                ->paginate(PagePaginator::make()->withDefaultPerPage(2))
                ->withData(),
            HasMany::make('mentoredCursor', 'scoreTeams')
                ->storedAs('teams')
                ->defaultSort(new SortDirective(new QueryTeamSort('mentorName'), false))
                ->paginate(CursorPaginator::make()->withDefaultSize(2))
                ->withData(),
        ];
    }
}
