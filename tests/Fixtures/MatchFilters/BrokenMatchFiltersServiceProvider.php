<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\MatchFilters;

use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use Illuminate\Support\ServiceProvider;

/**
 * Registers {@see BrokenAlbumResource} over the Eloquent provider, without routes.
 *
 * @internal
 */
final class BrokenMatchFiltersServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        JsonApi::register([LabelResource::class, TrackResource::class, AlbumResource::class, BrokenAlbumResource::class])->ignoreRoutes();
        JsonApi::provider(new EloquentDataProvider(['mfLabels' => Label::class, 'mfAlbums' => Album::class, 'mfBrokenAlbums' => Album::class, 'mfTracks' => Track::class]), priority: -128);
    }
}
