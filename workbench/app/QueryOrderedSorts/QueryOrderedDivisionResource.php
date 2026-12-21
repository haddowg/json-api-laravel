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
 * A division every team belongs to, its teams ordered by {@see QueryTeamSort} through their
 * foreign key: best top score first and lowest tier first by cursor, and most points first by
 * page number. `countedTeams` counts every page it serves.
 */
#[AsJsonApiResource(readOnly: true)]
final class QueryOrderedDivisionResource extends AbstractResource
{
    public static string $type = 'scoreDivisions';

    public function fields(): array
    {
        return [
            Id::make(),
            HasMany::make('rankedTeams', 'scoreTeams')
                ->storedAs('teams')
                ->defaultSort(new SortDirective(new QueryTeamSort('topScore'), true))
                ->paginate(CursorPaginator::make()->withDefaultSize(2))
                ->withData(),
            HasMany::make('tieredTeams', 'scoreTeams')
                ->storedAs('teams')
                ->defaultSort(new SortDirective(new QueryTeamSort('tier'), false))
                ->paginate(CursorPaginator::make()->withDefaultSize(2))
                ->withData(),
            HasMany::make('pointedTeams', 'scoreTeams')
                ->storedAs('teams')
                ->defaultSort(new SortDirective(new QueryTeamSort('points'), true))
                ->paginate(PagePaginator::make()->withDefaultPerPage(2))
                ->withData(),
            HasMany::make('countedTeams', 'scoreTeams')
                ->storedAs('teams')
                ->paginate(PagePaginator::make()->withDefaultPerPage(2)->withCount()),
        ];
    }
}
