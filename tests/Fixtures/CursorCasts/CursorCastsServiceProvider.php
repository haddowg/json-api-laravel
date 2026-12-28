<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\CursorCasts;

use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use Illuminate\Support\ServiceProvider;

final class CursorCastsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        JsonApi::register([CcTrackResource::class, CcSetResource::class, CcMasterResource::class, CcRecordResource::class]);
        JsonApi::provider(new EloquentDataProvider(['cc-tracks' => CcTrack::class, 'cc-sets' => CcSet::class, 'cc-masters' => CcMaster::class, 'cc-records' => CcRecord::class]), priority: -128);
    }
}
