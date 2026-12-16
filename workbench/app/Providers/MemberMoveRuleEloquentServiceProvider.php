<?php

declare(strict_types=1);

namespace Workbench\App\Providers;

use haddowg\JsonApiLaravel\DataPersister\Eloquent\EloquentDataPersister;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use Illuminate\Support\ServiceProvider;
use Workbench\App\MemberMoveRule\EloquentMrShelfResource;
use Workbench\App\MemberMoveRule\MrBookResource;
use Workbench\App\Models\MrBook;
use Workbench\App\Models\MrShelf;

/**
 * The member-move rule suite on the reference Eloquent provider and persister.
 */
final class MemberMoveRuleEloquentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        JsonApi::register([EloquentMrShelfResource::class, MrBookResource::class]);

        $modelByType = ['mr-shelves' => MrShelf::class, 'mr-books' => MrBook::class];
        JsonApi::provider(new EloquentDataProvider($modelByType), priority: -128);
        JsonApi::persister(new EloquentDataPersister($modelByType), priority: -128);
    }
}
