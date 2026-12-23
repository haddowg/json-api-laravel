<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows;

use haddowg\JsonApiLaravel\DataPersister\Eloquent\EloquentDataPersister;
use haddowg\JsonApiLaravel\DataPersister\InMemoryDataPersister;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider;
use haddowg\JsonApiLaravel\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiLaravel\DataProvider\InMemorySnapshotCoordinator;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use haddowg\JsonApiLaravel\Tests\Fixtures\IdKinds\IdKinds;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * Serves the {@see InverseCatalog} from Eloquent, or from memory when `inverse_rows.store` is
 * `memory`. `inverse_rows.resources` replaces the resources, `policy` names
 * the playlists' policy, `scoped` serves the playlists through {@see ScopedPlaylistProvider} and
 * `routes` turned off leaves only `jsonapi:optimize` to check the declarations.
 */
final class InverseRowsServiceProvider extends ServiceProvider
{
    public const array MODELS = [
        'playlists' => Playlist::class,
        'tracks' => Track::class,
        'episodes' => Episode::class,
        'albums' => Album::class,
        'listeners' => Listener::class,
    ];

    public function register(): void
    {
        /** @var list<class-string> $resources */
        $resources = config('inverse_rows.resources', []);
        JsonApi::register($resources !== [] ? $resources : [PlaylistResource::class, TrackResource::class, EpisodeResource::class, AlbumResource::class, ListenerResource::class, TallyTracksAction::class]);

        if (config('inverse_rows.routes', true) !== true) {
            JsonApi::ignoreRoutes();
        }
        $policy = config('inverse_rows.policy');
        if (\is_string($policy)) {
            Gate::policy(Playlist::class, $policy);
        }

        if (\in_array(KeyedWriterResource::class, $resources, true)) {
            $models = ['ikWriters' => IdKinds::model('writer'), 'ikBooks' => IdKinds::model('book')];
            JsonApi::provider(new EloquentDataProvider($models), priority: -128);
            JsonApi::persister(new EloquentDataPersister($models), priority: -128);

            return;
        }

        if (config('inverse_rows.store') !== 'memory') {
            JsonApi::provider(new EloquentDataProvider(self::MODELS), priority: -128);
            JsonApi::persister(new EloquentDataPersister(self::MODELS), priority: -128);
            if (config('inverse_rows.scoped') === true) {
                JsonApi::provider(new ScopedPlaylistProvider(new EloquentDataProvider(self::MODELS)));
            }

            return;
        }

        foreach (self::records() as $type => $rows) {
            $identify = static fn(object $row): string => \is_scalar($row->id ?? null) ? (string) $row->id : '';
            $provider = new InMemoryDataProvider($type, $rows, identify: $identify, coordinator: $this->app->make(InMemorySnapshotCoordinator::class));
            JsonApi::provider($provider);
            JsonApi::persister(new InMemoryDataPersister($type, $provider->store(), static fn(): \stdClass => new \stdClass()));
        }
    }

    /**
     * The visible rows of each type, each playlist holding its link rows.
     *
     * @return array<string, array<array-key, \stdClass>>
     */
    private static function records(): array
    {
        $records = ['playlists' => [], 'tracks' => [], 'episodes' => [], 'albums' => [], 'listeners' => []];
        foreach ([1 => 'Ada', 2 => 'Bix'] as $id => $name) {
            $records['listeners'][(string) $id] = (object) ['id' => (string) $id, 'name' => $name];
        }
        foreach ([1 => 'One', 2 => 'Two'] as $id => $name) {
            $records['albums'][(string) $id] = (object) ['id' => (string) $id, 'name' => $name, 'tracks' => []];
        }
        foreach (InverseCatalog::trackRows() as $id => [$title, $album]) {
            $track = (object) ['id' => (string) $id, 'title' => $title, 'album' => $records['albums'][(string) $album]];
            $records['tracks'][(string) $id] = $track;
            $records['albums'][(string) $album]->tracks[] = $track;
        }
        foreach (InverseCatalog::episodeRows() as $id => $title) {
            $records['episodes'][$id] = (object) ['id' => $id, 'title' => $title];
        }
        foreach (InverseCatalog::playlistRows() as [$id, $name, $curator, $private, $deleted]) {
            if (!$private && !$deleted) {
                $items = \array_filter(InverseCatalog::itemRows(), static fn(array $row): bool => $row['playlist_id'] === $id);
                $records['playlists'][(string) $id] = (object) [
                    'id' => (string) $id,
                    'name' => $name,
                    'curator' => $records['listeners'][(string) $curator],
                    'items' => \array_values(\array_map(static fn(array $row): PlaylistItem => (new PlaylistItem())->forceFill($row), $items)),
                ];
            }
        }

        return $records;
    }
}
