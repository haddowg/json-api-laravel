<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\MemberMove;

use haddowg\JsonApiLaravel\DataPersister\Eloquent\EloquentDataPersister;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use Illuminate\Support\ServiceProvider;
use Workbench\App\ForeignKey\Models\FkTeam;

/**
 * Adds `fk-squads` and the documented {@see MemberLocked} error to the Eloquent foreign-key
 * suite.
 *
 * @internal
 */
final class MemberMoveEloquentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        JsonApi::register([SquadResource::class, MemberLocked::class]);

        $modelByType = ['fk-squads' => FkTeam::class];
        JsonApi::provider(new EloquentDataProvider($modelByType), priority: -64);
        JsonApi::persister(new EloquentDataPersister($modelByType), priority: -64);
    }
}
