<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\CursorTimes;

use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use Illuminate\Support\ServiceProvider;

final class CursorTimesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        JsonApi::register([CtTrackResource::class, CtSetResource::class]);
        JsonApi::provider(new EloquentDataProvider(['ct-tracks' => CtTrack::class, 'ct-sets' => CtSet::class]), priority: -128);
    }
}
