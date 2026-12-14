<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AtomicRefusal;

use haddowg\JsonApi\Resource\Field\Accessor;
use haddowg\JsonApiLaravel\DataPersister\InMemoryDataPersister;
use haddowg\JsonApiLaravel\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use haddowg\JsonApiLaravel\Tests\Fixtures\AtomicAllowList\NonTransactionalPersister;
use Illuminate\Support\ServiceProvider;

/**
 * Adds the two types an Atomic Operations batch refuses beside the workbench surface:
 * `ledgers`, written through a persister that is not transactional, and `drafts`, written
 * through a transactional one but declared `atomic: false`. Here `drafts` is an in-memory
 * store; {@see EloquentAtomicRefusalServiceProvider} makes it an Eloquent model.
 */
class AtomicRefusalServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        JsonApi::register([DraftResource::class, LedgerResource::class]);

        JsonApi::provider(new InMemoryDataProvider('ledgers', []));
        JsonApi::persister(new NonTransactionalPersister('ledgers'));

        $this->registerDrafts();
    }

    protected function registerDrafts(): void
    {
        $drafts = new InMemoryDataProvider(
            'drafts',
            [],
            identify: static fn(object $item): string => \is_string($id = Accessor::get($item, 'id')) ? $id : '',
            assignId: static function (object $item, string $id): void {
                Accessor::set($item, 'id', $id);
            },
        );
        JsonApi::provider($drafts);
        JsonApi::persister(new InMemoryDataPersister('drafts', $drafts->store(), static fn(): DraftRecord => new DraftRecord()));
    }
}
