<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature\MusicCatalog;

use haddowg\JsonApi\Operation\QueryParameters;
use haddowg\JsonApi\Pagination\OffsetWindow;
use haddowg\JsonApi\Pagination\PartitionedWindow;
use haddowg\JsonApi\Resource\Filter\WhereIn;
use haddowg\JsonApiLaravel\DataProvider\CollectionCriteria;
use haddowg\JsonApiLaravel\DataProvider\DataProviderRegistry;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider;
use haddowg\JsonApiLaravel\DataProvider\PartitionCriteria;
use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversNothing;
use Workbench\App\MusicCatalog\Models\Playlist;
use Workbench\App\MusicCatalog\Models\Track;
use Workbench\App\MusicCatalog\Providers\MusicCatalogEloquentServiceProvider;
use Workbench\Database\Seeders\McCatalogSeeder;

/**
 * The Eloquent arm of the partitioned-pages suite, which reads every partition in one
 * `ROW_NUMBER` query over a migrated and seeded SQLite database.
 *
 * @internal
 */
#[CoversNothing]
final class EloquentPartitionedPagesTest extends PartitionedPagesTestCase
{
    /**
     * @var list<string>
     */
    private array $queries = [];

    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            JsonApiServiceProvider::class,
            MusicCatalogEloquentServiceProvider::class,
        ];
    }

    /**
     * @param \Illuminate\Foundation\Application $app
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $app['config'];
        $config->set('database.default', 'testing');
        $config->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(\dirname(__DIR__, 3) . '/workbench/database/migrations');
    }

    protected function seedPartitions(): void
    {
        (new McCatalogSeeder())->run();

        foreach (self::TRACKS as $row) {
            Track::query()->updateOrCreate(['id' => $row['id']], $row);
        }
        foreach (self::PLAYLISTS as $id => [$title, $slug]) {
            Playlist::query()->create(['id' => $id, 'owner_id' => null, 'title' => $title, 'slug' => $slug, 'public' => true]);
        }
        DB::table('mc_playlist_track_plain')->delete();
        foreach (self::PLAYLIST_TRACKS as $playlist => $tracks) {
            foreach ($tracks as $track) {
                DB::table('mc_playlist_track_plain')->insert(['playlist_id' => $playlist, 'track_id' => $track]);
            }
        }

        DB::listen(function (\Illuminate\Database\Events\QueryExecuted $query): void {
            $this->queries[] = $query->sql;
        });
    }

    public function test_the_collection_is_read_once_per_page(): void
    {
        $this->queries = [];
        $this->fetch('/tracks?filter[album]=2,1&page[partition]=album');

        // One windowed read of the tracks; the playlists linkage is read by its own window.
        $tracks = \array_filter($this->queries, static fn(string $sql): bool => \str_contains($sql, 'from "mc_tracks"'));
        self::assertCount(1, $tracks, \implode("\n", $this->queries));
        self::assertStringContainsString('row_number() over (partition by "mc_tracks"."album_id"', (string) \current($tracks));
    }

    public function test_the_playlists_are_read_in_one_query(): void
    {
        $this->queries = [];
        $this->fetch(\sprintf('/tracks?filter[playlist]=%s,%s&page[partition]=playlist&withCount=_self_', self::EVENING, self::MORNING), countable: true);

        $windowed = \array_filter($this->queries, static fn(string $sql): bool => \str_contains($sql, 'row_number() over (partition by "jsonapi_partition"."playlist_id"'));
        self::assertCount(1, $windowed, \implode("\n", $this->queries));
    }

    public function test_a_cursor_page_sorted_through_a_relation_is_read_once(): void
    {
        $this->queries = [];
        $this->get(\sprintf('/tracks?filter[playlist]=%s,%s&page[partition]=playlist&page[kind]=cursor&page[size]=2&sort=albumTitle', self::EVENING, self::MORNING), ['Accept' => self::MEDIA_TYPE])->assertOk();

        $tracks = \array_filter($this->queries, static fn(string $sql): bool => \str_starts_with($sql, 'select * from (select "mc_tracks".*'));
        self::assertCount(1, $tracks, \implode("\n", $this->queries));
    }

    public function test_the_provider_counts_each_partition_of_a_root_column(): void
    {
        // A filter on the model's own album_id column rather than through the relation, and
        // no explicit default, so all three of album 1's tracks count.
        $provider = $this->app?->make(DataProviderRegistry::class)->forType('tracks');
        self::assertInstanceOf(EloquentDataProvider::class, $provider);
        $this->queries = [];

        $result = $provider->fetchPartitioned('tracks', PartitionCriteria::of(
            new CollectionCriteria(
                new QueryParameters([], [], [], ['albumColumn' => '2,1,3'], []),
                filters: [WhereIn::make('albumColumn', 'album_id')->acceptsList()->build()],
                wantsCount: true,
            ),
            new PartitionedWindow('albumColumn', ['2', '1', '3'], new OffsetWindow(0, 2)),
        ));

        $ids = static fn(iterable $items): array => \array_map(static fn(object $track): int => $track instanceof Track && \is_numeric($track->getKey()) ? (int) $track->getKey() : 0, [...$items]);
        self::assertSame([1, 2], $ids($result->partition('1')->items));
        self::assertSame(3, $result->partition('1')->total);
        self::assertSame([4], $ids($result->partition('2')->items));
        self::assertSame(1, $result->partition('2')->total);
        self::assertSame([], $ids($result->partition('3')->items));
        self::assertSame(0, $result->partition('3')->total);

        $counted = \array_filter($this->queries, static fn(string $sql): bool => \str_contains($sql, 'count(*) over (partition by'));
        self::assertCount(1, $counted);
        self::assertCount(1, $this->queries, \implode("\n", $this->queries));
    }
}
