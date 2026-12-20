<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\CreateLocation;

use haddowg\JsonApi\Resource\Field\Accessor;
use haddowg\JsonApiLaravel\DataPersister\Eloquent\EloquentDataPersister;
use haddowg\JsonApiLaravel\DataPersister\InMemoryDataPersister;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider;
use haddowg\JsonApiLaravel\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

/**
 * The create `Location` suite, on Eloquent or the in-memory witness by
 * `create_location.store`. The standalone `clPings` pair has no Eloquent form, so it is on
 * the in-memory store either way.
 */
final class CreateLocationServiceProvider extends ServiceProvider
{
    private const array TYPES = ['clNotes', 'clReceipts', 'clTokens'];

    public function register(): void
    {
        JsonApi::register([
            ClNoteResource::class,
            ClReceiptResource::class,
            ClTokenResource::class,
            ClPingSerializer::class,
            ClPingHydrator::class,
        ]);

        $this->inMemory('clPings');

        if (config('create_location.store') === 'memory') {
            foreach (self::TYPES as $type) {
                $this->inMemory($type);
            }

            return;
        }

        $models = \array_fill_keys(self::TYPES, ClNote::class);
        JsonApi::provider(new EloquentDataProvider($models), priority: -128);
        JsonApi::persister(new EloquentDataPersister($models), priority: -128);
    }

    public static function migrate(): void
    {
        Schema::create('cl_notes', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('body')->default('');
        });
    }

    private function inMemory(string $type): void
    {
        $provider = new InMemoryDataProvider(
            $type,
            [],
            identify: static function (object $row): string {
                $id = Accessor::get($row, 'id');

                return \is_scalar($id) ? (string) $id : '';
            },
            assignId: static function (object $row, string $id): void {
                Accessor::set($row, 'id', $id);
            },
        );
        JsonApi::provider($provider);
        JsonApi::persister(new InMemoryDataPersister($type, $provider->store(), static fn(): ClNoteRecord => new ClNoteRecord()));
    }
}
