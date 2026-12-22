<?php

declare(strict_types=1);

namespace Workbench\App\QueryOrderedSorts;

use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Pagination\PagePaginator;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Sort\SortDirective;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;

/**
 * A league holding every team through a pivot table, ordered by {@see QueryTeamSort}: best top
 * score first by cursor and most points first by page number, through the plain join and
 * through a join whose pivot carries each team's slot.
 */
#[AsJsonApiResource(readOnly: true)]
final class QueryOrderedLeagueResource extends AbstractResource
{
    public static string $type = 'scoreLeagues';

    public function fields(): array
    {
        return [
            Id::make(),
            BelongsToMany::make('teams', 'scoreTeams')->paginate(CursorPaginator::make()->withDefaultSize(2)),
            BelongsToMany::make('rankedTeams', 'scoreTeams')
                ->storedAs('teams')
                ->defaultSort(new SortDirective(new QueryTeamSort('topScore'), true))
                ->paginate(CursorPaginator::make()->withDefaultSize(2))
                ->withData(),
            BelongsToMany::make('rankedSlots', 'scoreTeams')
                ->storedAs('slottedTeams')
                ->fields(Integer::make('slot')->build())
                ->defaultSort(new SortDirective(new QueryTeamSort('topScore'), true))
                ->paginate(CursorPaginator::make()->withDefaultSize(2))
                ->withData(),
            BelongsToMany::make('pointedTeams', 'scoreTeams')
                ->storedAs('teams')
                ->defaultSort(new SortDirective(new QueryTeamSort('points'), true))
                ->paginate(PagePaginator::make()->withDefaultPerPage(2))
                ->withData(),
            BelongsToMany::make('pointedSlots', 'scoreTeams')
                ->storedAs('slottedTeams')
                ->fields(Integer::make('slot')->build())
                ->defaultSort(new SortDirective(new QueryTeamSort('points'), true))
                ->paginate(PagePaginator::make()->withDefaultPerPage(2))
                ->withData(),
        ];
    }
}
