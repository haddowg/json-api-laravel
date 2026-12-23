<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\FieldDefaults;

use haddowg\JsonApiLaravel\DataPersister\Eloquent\EloquentDataPersister;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider;
use haddowg\JsonApiLaravel\Event\BeforeCreateEvent;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

/**
 * @internal
 */
final class FieldDefaultsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        JsonApi::register([BroadcastResource::class, DraftBroadcast::class]);
        JsonApi::provider(new EloquentDataProvider(['broadcasts' => Broadcast::class]), priority: -128);
        JsonApi::persister(new EloquentDataPersister(['broadcasts' => Broadcast::class]), priority: -128);
    }

    public function boot(): void
    {
        Event::listen(BeforeCreateEvent::class, [BeforeCreateRecorder::class, 'handle']);
    }
}
