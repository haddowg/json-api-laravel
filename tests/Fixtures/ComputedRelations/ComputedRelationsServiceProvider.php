<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\ComputedRelations;

use haddowg\JsonApi\Serializer\RelationshipLoadStateInterface;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentRelationshipLoadState;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use Illuminate\Support\ServiceProvider;

/**
 * Serves imports, accounts, teams and entries over Eloquent, and `auditors` (accounts again)
 * through a scoping provider that hides account 4.
 *
 * @internal
 */
final class ComputedRelationsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        JsonApi::register([ImportResource::class, AccountResource::class, TeamResource::class, EntryResource::class, AuditorResource::class]);

        JsonApi::provider(new EloquentDataProvider([
            'imports' => Import::class,
            'accounts' => Account::class,
            'teams' => Team::class,
            'entries' => Entry::class,
        ]), priority: -128);
        JsonApi::provider(new HidingAuditorProvider(['4']));

        $this->app->singleton(RelationshipLoadStateInterface::class, EloquentRelationshipLoadState::class);
    }
}
