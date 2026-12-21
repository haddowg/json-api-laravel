<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\EloquentOnlyCriteria;

use haddowg\JsonApiLaravel\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use Illuminate\Support\ServiceProvider;
use Workbench\App\Domain\ScoreGroup;
use Workbench\App\Domain\ScoreTeam;
use Workbench\App\Support\ConformanceFixtures;

/**
 * The types ordered by sorts that build their own Eloquent expression, and filtered by one
 * that applies its own Eloquent query fragment, served by the in-memory provider, which can
 * run neither.
 *
 * @internal
 */
final class EloquentOnlyCriteriaInMemoryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $teams = [];
        foreach (ConformanceFixtures::scoreTeams() as $row) {
            $teams[(string) $row['id']] = new ScoreTeam((string) $row['id'], $row['name'], $row['base'], $row['bonus'], $row['scores']);
        }

        JsonApi::discover([\dirname(__DIR__, 3) . '/workbench/app/QueryOrderedSorts']);

        JsonApi::provider(new InMemoryDataProvider('scoreTeams', $teams));
        foreach (['scoreLeagues', 'scoreDivisions'] as $type) {
            JsonApi::provider(new InMemoryDataProvider($type, ['1' => new ScoreGroup('1', \array_values($teams), \array_values($teams))]));
        }
    }
}
