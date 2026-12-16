<?php

declare(strict_types=1);

namespace Workbench\App\Providers;

use haddowg\JsonApiLaravel\DataPersister\Eloquent\EloquentDataPersister;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use Illuminate\Support\ServiceProvider;
use Workbench\App\Models\RoNote;
use Workbench\App\ReadOnlyRelationships\DraftRoNote;
use Workbench\App\ReadOnlyRelationships\RoNoteResource;

/**
 * The read-only relationship suite on the reference Eloquent provider and persister.
 */
final class ReadOnlyRelationshipsEloquentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        JsonApi::register([RoNoteResource::class, DraftRoNote::class]);

        $modelByType = ['roNotes' => RoNote::class];
        JsonApi::provider(new EloquentDataProvider($modelByType), priority: -128);
        JsonApi::persister(new EloquentDataPersister($modelByType), priority: -128);
    }
}
