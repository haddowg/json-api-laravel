<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseKeys;

use haddowg\JsonApiLaravel\DataPersister\Eloquent\EloquentDataPersister;
use haddowg\JsonApiLaravel\DataPersister\InMemoryDataPersister;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider;
use haddowg\JsonApiLaravel\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiLaravel\DataProvider\InMemorySnapshotCoordinator;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows\Album;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows\Episode;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows\Listener;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows\ListenerResource;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows\Playlist;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows\PlaylistItem;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows\TallyTracksAction;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows\Track;
use Illuminate\Support\ServiceProvider;

/**
 * Serves the {@see KeysCatalog} from Eloquent, or from memory when `inverse_keys.store` is
 * `memory`, its private playlist left out.
 */
final class InverseKeysServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        JsonApi::register([KeysPlaylistResource::class, KeysTrackResource::class, KeysAlbumResource::class, ListenerResource::class, EpisodeKeyResource::class, MixResource::class, ClipResource::class, SampleResource::class, TallyTracksAction::class]);

        if (config('inverse_keys.store') !== 'memory') {
            $models = ['listeners' => Listener::class, 'playlists' => Playlist::class, 'tracks' => Track::class, 'albums' => Album::class, 'episodes' => Episode::class, 'mixes' => Mix::class, 'clips' => Clip::class, 'samples' => Sample::class];
            JsonApi::provider(new EloquentDataProvider($models), priority: -128);
            JsonApi::persister(new EloquentDataPersister($models), priority: -128);

            return;
        }

        $identify = static function (string $type): \Closure {
            return static fn(object $row): string => match ($type) {
                'samples' => self::text($row->code ?? null),
                'clips' => 'clip-' . self::text($row->id ?? null),
                'mixes' => KeysCatalog::MIX,
                default => self::text($row->id ?? null),
            };
        };
        foreach (self::records() as $type => $rows) {
            $byId = [];
            foreach ($rows as $row) {
                $byId[$identify($type)($row)] = $row;
            }
            $provider = new InMemoryDataProvider($type, $byId, identify: $identify($type), coordinator: $this->app->make(InMemorySnapshotCoordinator::class));
            JsonApi::provider($provider);
            JsonApi::persister(new InMemoryDataPersister($type, $provider->store(), static fn(): \stdClass => new \stdClass()));
        }
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }

    /**
     * @return array<string, list<\stdClass>>
     */
    private static function records(): array
    {
        $rows = KeysCatalog::rows();
        $objects = static fn(string $table): array => \array_map(static fn(array $row): \stdClass => (object) $row, $rows[$table]);
        $records = ['listeners' => $objects('ir_listeners'), 'albums' => $objects('ir_albums'), 'tracks' => $objects('ir_tracks'), 'episodes' => $objects('ir_episodes'), 'mixes' => $objects('ir_mixes'), 'clips' => $objects('ir_clips'), 'samples' => $objects('ir_samples'), 'playlists' => []];
        foreach ($records['albums'] as $album) {
            $album->tracks = \array_values(\array_filter($records['tracks'], static fn(\stdClass $track): bool => $track->album_id === $album->id));
            foreach ($album->tracks as $track) {
                $track->album = $album;
            }
        }
        foreach ($objects('ir_playlists') as $playlist) {
            if ($playlist->private === true) {
                continue;
            }
            $owned = static fn(string $table, string $owner): array => \array_values(\array_filter($rows[$table], static fn(array $row): bool => $row[$owner] === $playlist->id));
            $playlist->items = \array_map(static fn(array $row): PlaylistItem => (new PlaylistItem())->forceFill($row), $owned('ir_playlist_items', 'playlist_id'));
            $playlist->samples = \array_map(static fn(array $row): SampleEntry => (new SampleEntry())->forceFill($row), $owned('ir_sample_entries', 'owner_id'));
            $records['playlists'][] = $playlist;
        }

        return $records;
    }
}
