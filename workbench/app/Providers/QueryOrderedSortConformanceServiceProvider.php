<?php

declare(strict_types=1);

namespace Workbench\App\Providers;

use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use Illuminate\Support\ServiceProvider;
use Workbench\App\Models\ScoreDivision;
use Workbench\App\Models\ScoreLeague;
use Workbench\App\Models\ScoreTeam;

/**
 * The cursor-sort conformance types ordered by sorts that build their own expressions, over
 * the reference Eloquent provider with no sort arm registered.
 */
final class QueryOrderedSortConformanceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        JsonApi::discover([\dirname(__DIR__) . '/QueryOrderedSorts']);

        JsonApi::provider(
            new EloquentDataProvider([
                'scoreTeams' => ScoreTeam::class,
                'scoreLeagues' => ScoreLeague::class,
                'scoreDivisions' => ScoreDivision::class,
                'scoreCups' => ScoreLeague::class,
                'scoreConferences' => ScoreDivision::class,
            ]),
            priority: -128,
        );
    }
}
