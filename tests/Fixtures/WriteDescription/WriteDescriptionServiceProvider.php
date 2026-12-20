<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\WriteDescription;

use haddowg\JsonApiLaravel\DataPersister\InMemoryDataPersister;
use haddowg\JsonApiLaravel\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use Illuminate\Support\ServiceProvider;

/**
 * Wires `shelves`, `volumes` and the standalone `shelfmarks` over in-memory stores. The
 * document is built from the declarations alone, so there is no Eloquent twin.
 *
 * @internal
 */
final class WriteDescriptionServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        JsonApi::register([ShelfResource::class, VolumeResource::class, ShelfmarkSerializer::class]);

        $odes = new Volume('v1', 'Odes');
        $shelves = new InMemoryDataProvider(
            'shelves',
            ['s1' => new Shelf('s1', 'Poetry', [$odes], $odes)],
            identify: static fn(object $shelf): string => $shelf instanceof Shelf ? $shelf->id : '',
        );
        $volumes = new InMemoryDataProvider(
            'volumes',
            ['v1' => $odes],
            identify: static fn(object $volume): string => $volume instanceof Volume ? $volume->id : '',
        );
        JsonApi::provider($shelves);
        JsonApi::provider($volumes);
        JsonApi::provider(new InMemoryDataProvider(
            'shelfmarks',
            ['v1' => $odes],
            identify: static fn(object $volume): string => $volume instanceof Volume ? $volume->id : '',
        ));
        JsonApi::persister(new InMemoryDataPersister('shelves', $shelves->store(), static fn(): Shelf => new Shelf()));
        JsonApi::persister(new InMemoryDataPersister('volumes', $volumes->store(), static fn(): Volume => new Volume()));
    }
}
