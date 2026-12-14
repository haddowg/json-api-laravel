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
 * through a transactional one but declared `atomic: false`, plus `memos`, which a batch may
 * write and which links to a draft. Here both are in-memory stores;
 * {@see EloquentAtomicRefusalServiceProvider} makes them Eloquent models.
 */
class AtomicRefusalServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        JsonApi::register([DraftResource::class, LedgerResource::class, MemoResource::class]);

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

        $memos = new InMemoryDataProvider(
            'memos',
            [],
            identify: static fn(object $item): string => \is_string($id = Accessor::get($item, 'id')) ? $id : '',
            assignId: static function (object $item, string $id): void {
                Accessor::set($item, 'id', $id);
            },
        );
        JsonApi::provider($memos);
        JsonApi::persister(new InMemoryDataPersister(
            'memos',
            $memos->store(),
            static fn(): MemoRecord => new MemoRecord(),
            static fn(string $type, string $id): ?object => $type === 'drafts' ? $drafts->store()->find($id) : null,
        ));
    }
}
