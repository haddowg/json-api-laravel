<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AtomicRefusal;

use haddowg\JsonApiLaravel\DataPersister\Eloquent\EloquentDataPersister;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * {@see AtomicRefusalServiceProvider} with `drafts` and `memos` stored through Eloquent.
 */
final class EloquentAtomicRefusalServiceProvider extends AtomicRefusalServiceProvider
{
    /**
     * Creates the `drafts` and `memos` tables.
     */
    public static function migrate(): void
    {
        Schema::create('drafts', static function (Blueprint $table): void {
            $table->id();
            $table->string('title');
        });
        Schema::create('memos', static function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->foreignId('draft_id')->nullable();
        });
    }

    protected function registerDrafts(): void
    {
        $models = ['drafts' => Draft::class, 'memos' => Memo::class];
        JsonApi::provider(new EloquentDataProvider($models));
        JsonApi::persister(new EloquentDataPersister($models));
    }
}
