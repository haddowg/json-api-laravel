<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AtomicRefusal;

use haddowg\JsonApiLaravel\DataPersister\Eloquent\EloquentDataPersister;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * {@see AtomicRefusalServiceProvider} with `drafts` stored through Eloquent.
 */
final class EloquentAtomicRefusalServiceProvider extends AtomicRefusalServiceProvider
{
    /**
     * Creates the `drafts` table.
     */
    public static function migrate(): void
    {
        Schema::create('drafts', static function (Blueprint $table): void {
            $table->id();
            $table->string('title');
        });
    }

    protected function registerDrafts(): void
    {
        JsonApi::provider(new EloquentDataProvider(['drafts' => Draft::class]));
        JsonApi::persister(new EloquentDataPersister(['drafts' => Draft::class]));
    }
}
