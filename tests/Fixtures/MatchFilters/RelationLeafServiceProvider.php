<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\MatchFilters;

use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider;
use haddowg\JsonApiLaravel\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use Illuminate\Support\ServiceProvider;

/**
 * Registers {@see RelationLeafTrackResource} beside the match-filter types, over the store
 * named by `match_filters.store`, `eloquent` or `memory`.
 *
 * @internal
 */
final class RelationLeafServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        JsonApi::register([LabelResource::class, AlbumResource::class, TrackResource::class, RelationLeafTrackResource::class]);

        if (config('match_filters.store') !== 'memory') {
            JsonApi::provider(new EloquentDataProvider(['mfLabels' => Label::class, 'mfAlbums' => Album::class, 'mfTracks' => Track::class, 'mfLeafTracks' => Track::class]), priority: -128);

            return;
        }

        $tracks = ['1' => new TrackRecord('1', 'Blue in Green', null, null)];
        JsonApi::provider(new InMemoryDataProvider('mfLabels', []));
        JsonApi::provider(new InMemoryDataProvider('mfAlbums', []));
        JsonApi::provider(new InMemoryDataProvider('mfTracks', $tracks));
        JsonApi::provider(new InMemoryDataProvider('mfLeafTracks', $tracks));
    }
}
