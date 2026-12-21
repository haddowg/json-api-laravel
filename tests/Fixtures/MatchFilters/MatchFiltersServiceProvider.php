<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\MatchFilters;

use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider;
use haddowg\JsonApiLaravel\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use Illuminate\Support\ServiceProvider;

/**
 * Wires `mfLabels`, `mfAlbums` and `mfTracks` over the store named by
 * `match_filters.store`, `eloquent` or `memory`, both seeded from the same rows.
 *
 * Label 1 Atlantic is visible and label 2 Verve hidden. Album 1 Kind of Blue is Atlantic's,
 * album 2 Nightfall is Verve's and archived, and album 3 Sessions has no label. Each track's
 * mix and master takes run 1:(2, 2), 2:(3, 1), 3:(1, none), 4:(none, none), 5:(4, 5) and
 * 6:(0, 0). Tracks 1, 2 and 4 are on album 1, track 3 on album 2, track 5 on none and track
 * 6 on album 3.
 *
 * @internal
 */
final class MatchFiltersServiceProvider extends ServiceProvider
{
    /**
     * @return array<int, array{name: string, hidden: bool}>
     */
    public static function labels(): array
    {
        return [1 => ['name' => 'Atlantic', 'hidden' => false], 2 => ['name' => 'Verve', 'hidden' => true]];
    }

    /**
     * @return array<int, array{title: string, label: ?int, archived: ?string}>
     */
    public static function albums(): array
    {
        return [
            1 => ['title' => 'Kind of Blue', 'label' => 1, 'archived' => null],
            2 => ['title' => 'Nightfall', 'label' => 2, 'archived' => '2020-01-01'],
            3 => ['title' => 'Sessions', 'label' => null, 'archived' => null],
        ];
    }

    /**
     * @return array<int, array{title: string, mix: ?int, master: ?int, album: ?int}>
     */
    public static function tracks(): array
    {
        return [
            1 => ['title' => 'Blue in Green', 'mix' => 2, 'master' => 2, 'album' => 1],
            2 => ['title' => 'Freddie', 'mix' => 3, 'master' => 1, 'album' => 1],
            3 => ['title' => 'Moonlight', 'mix' => 1, 'master' => null, 'album' => 2],
            4 => ['title' => 'So What', 'mix' => null, 'master' => null, 'album' => 1],
            5 => ['title' => 'Interlude', 'mix' => 4, 'master' => 5, 'album' => null],
            6 => ['title' => 'Outro', 'mix' => 0, 'master' => 0, 'album' => 3],
        ];
    }

    public function register(): void
    {
        JsonApi::register([LabelResource::class, AlbumResource::class, TrackResource::class]);

        if (config('match_filters.store') !== 'memory') {
            JsonApi::provider(new EloquentDataProvider(['mfLabels' => Label::class, 'mfAlbums' => Album::class, 'mfTracks' => Track::class]), priority: -128);

            return;
        }

        $labels = [];
        foreach (self::labels() as $id => $row) {
            $labels[(string) $id] = new LabelRecord((string) $id, $row['name'], $row['hidden']);
        }
        $albums = [];
        foreach (self::albums() as $id => $row) {
            $albums[(string) $id] = new AlbumRecord((string) $id, $row['title'], $row['label'] !== null ? $labels[(string) $row['label']] : null, $row['archived']);
        }
        $tracks = [];
        foreach (self::tracks() as $id => $row) {
            $album = $row['album'] !== null ? $albums[(string) $row['album']] : null;
            $tracks[(string) $id] = $track = new TrackRecord((string) $id, $row['title'], $row['mix'], $row['master'], $album);
            if ($album !== null) {
                $album->tracks[] = $track;
            }
        }

        JsonApi::provider(new VisibleLabelsProvider($labels));
        JsonApi::provider(new InMemoryDataProvider('mfAlbums', $albums));
        JsonApi::provider(new InMemoryDataProvider('mfTracks', $tracks));
    }
}
