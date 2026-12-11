<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature\MusicCatalog;

use haddowg\JsonApiLaravel\DataProvider\DataProviderRegistry;
use haddowg\JsonApiLaravel\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use PHPUnit\Framework\Attributes\CoversNothing;
use Workbench\App\MusicCatalog\Domain\Album;
use Workbench\App\MusicCatalog\Domain\Playlist;
use Workbench\App\MusicCatalog\Domain\Track;
use Workbench\App\MusicCatalog\Providers\MusicCatalogInMemoryServiceProvider;

/**
 * The in-memory arm of the partitioned-pages suite, which pages each partition off the
 * seeded in-memory providers.
 *
 * @internal
 */
#[CoversNothing]
final class InMemoryPartitionedPagesTest extends PartitionedPagesTestCase
{
    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            JsonApiServiceProvider::class,
            MusicCatalogInMemoryServiceProvider::class,
        ];
    }

    protected function seedPartitions(): void
    {
        $tracks = $this->provider('tracks')->store();
        $albums = $this->provider('albums')->store();
        $playlists = $this->provider('playlists')->store();

        foreach ($playlists->all() as $playlist) {
            \assert($playlist instanceof Playlist);
            $playlist->tracks = [];
        }
        foreach ($albums->all() as $album) {
            \assert($album instanceof Album);
            $album->tracks = [];
        }

        $byId = [];
        foreach (self::TRACKS as $row) {
            $track = $tracks->find((string) $row['id']) ?? new Track(id: (string) $row['id']);
            \assert($track instanceof Track);
            $album = $albums->find((string) $row['album_id']);
            \assert($album instanceof Album);
            $track->title = $row['title'];
            $track->track_number = $row['track_number'];
            $track->length_seconds = $row['length_seconds'];
            $track->explicit = $row['explicit'];
            $track->genres = $row['genres'];
            $track->preview_offset = $row['preview_offset'];
            $track->album = $album;
            $track->playlists = [];
            $album->tracks[] = $track;
            $tracks->save($track);
            $byId[$row['id']] = $track;
        }

        foreach (self::PLAYLISTS as $id => [$title, $slug]) {
            $playlist = new Playlist(id: $id, title: $title, slug: $slug);
            foreach (self::PLAYLIST_TRACKS[$id] as $trackId) {
                $playlist->tracks[] = $byId[$trackId];
                $byId[$trackId]->playlists[] = $playlist;
            }
            $playlists->save($playlist);
        }
    }

    private function provider(string $type): InMemoryDataProvider
    {
        $provider = $this->app?->make(DataProviderRegistry::class)->forType($type);
        self::assertInstanceOf(InMemoryDataProvider::class, $provider);

        return $provider;
    }
}
