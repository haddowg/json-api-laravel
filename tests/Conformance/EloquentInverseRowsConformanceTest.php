<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Resource\Field\BelongsToManyBuilder;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Filter\WhereHas;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApi\Resource\Sort\SortDirective;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\StoredKey;
use haddowg\JsonApiLaravel\Server\ServableResourceWarmer;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows\ClosedPlaylistPolicy;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows\InverseCatalog;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows\PlaylistItem;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows\ScopedPlaylistProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;

/**
 * {@see InverseRowsConformanceTestCase} against the Eloquent provider, on SQLite, or on the
 * database `JSONAPI_TEST_DB` names.
 *
 * @internal
 */
#[CoversNothing]
final class EloquentInverseRowsConformanceTest extends InverseRowsConformanceTestCase
{
    protected function store(): string
    {
        return 'eloquent';
    }

    /**
     * @param \Illuminate\Foundation\Application $app
     */
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $app['config'];
        $driver = \getenv('JSONAPI_TEST_DB');
        $config->set('database.default', 'testing');
        $config->set('database.connections.testing', match ($driver) {
            'mysql', 'pgsql' => [
                'driver' => $driver,
                'host' => '127.0.0.1',
                'port' => (int) \getenv('JSONAPI_TEST_DB_PORT'),
                'database' => 'jsonapi',
                'username' => $driver === 'mysql' ? 'root' : 'postgres',
                'password' => 'secret',
                'charset' => $driver === 'mysql' ? 'utf8mb4' : 'utf8',
                'prefix' => '',
            ],
            default => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''],
        });
    }

    #[Test]
    public function aPageOfMembersReadsItsOwnersInOneKeyQueryAndOneRowQuery(): void
    {
        foreach ([
            '/api/tracks?include=playlists',
            '/api/tracks?include=playlists&relatedQuery[playlists][sort]=-position',
        ] as $uri) {
            // Two statements however many tracks are on the page: the paged owner keys with their
            // link rows, then the owners.
            self::assertCount(1, $this->statements($uri, 'inner join'), $uri);
            self::assertCount(2, $this->statements($uri, 'from "ir_playlists"'), $uri);
        }

        self::assertCount(1, $this->statements('/api/tracks?withCount=playlists', '"ir_playlist_items"'));
        self::assertCount(2, $this->statements('/api/albums?include=tracks.playlists', 'from "ir_playlists"'));
    }

    #[Test]
    public function aFilterThroughTheInverseIsOneCorrelatedExists(): void
    {
        $statements = $this->statements('/api/tracks?filter[playlistName]=Party', '"ir_playlist_items"');
        $key = DB::connection()->getDriverName() === 'mysql' ? '"ir_tracks"."id"' : 'CAST("ir_tracks"."id" AS TEXT)';

        self::assertCount(1, $statements);
        self::assertStringContainsString(
            'where exists (select * from "ir_playlists" inner join "ir_playlist_items" on "ir_playlists"."id" = "ir_playlist_items"."playlist_id" where "ir_playlist_items"."item_type" in (?, ?) and "ir_playlists"."deleted_at" is null and "ir_playlists"."private" = ? and "ir_playlists"."name" = ? and "ir_playlist_items"."item_id" = ' . $key . ')',
            $statements[0],
        );
    }

    #[Test]
    public function pivotSortsAndFiltersReadTheOneRowThatCounts(): void
    {
        $this->withTracksPlaylists(
            InverseCatalog::playlists()
                ->withFilters(Where::make('note', 'pivot.note'), Where::make('adder', 'name')->through('pivot.addedBy'), WhereHas::make('added', 'addedBy')->through('pivot'))
                ->withSorts(SortByField::make('adderName', 'name')->through('pivot.addedBy')),
        );

        $ids = fn(string $query): array => \array_column($this->data('/api/tracks/1/playlists?' . $query), 'id');
        self::assertSame(['3', '5', '1', '6'], $ids('sort=position'));
        self::assertSame(['6', '1', '5', '3'], $ids('sort=-addedAt'));
        self::assertSame(['6'], $ids('filter[note]=drive'));
        self::assertSame(['1', '3', '5', '6'], $ids('filter[added]=1'));
        self::assertSame(['6', '1', '5', '3'], $ids('sort=adderName,-position'));
        self::assertSame(['3'], $ids('filter[adder]=Bix'));
        // Playlist 1 links the track again, in a row that never counts.
        self::assertSame([], $ids('filter[note]=duplicate'));

        $accept = self::PROFILED;
        self::assertSame([['6', '1', '5', '3'], ['6', '1'], [], []], $this->linkageOf($this->read('/api/tracks?include=playlists&relatedQuery[playlists][sort]=-position', accept: $accept)));
        self::assertSame([[], ['1'], [], []], $this->linkageOf($this->read('/api/tracks?include=playlists&relatedQuery[playlists][filter][note]=opener', accept: $accept)));
        self::assertSame(1, $this->read('/api/tracks?withCount=playlists&relatedQuery[playlists][filter][note]=opener', accept: $accept)->json('data.1.relationships.playlists.meta.total'));
        self::assertSame(1, $this->read('/api/tracks/1/playlists?withCount=_self_&filter[note]=drive', accept: $accept)->json('meta.total'));
    }

    #[Test]
    public function anInheritedPivotFieldOrdersTheInverseByDefaultAndACursorPages(): void
    {
        $this->withTracksPlaylists(InverseCatalog::playlists()
            ->defaultSort(new SortDirective(SortByField::make('addedAt'), descending: true))
            ->paginate(CursorPaginator::make()->withDefaultSize(3)));

        $first = $this->read('/api/tracks/1/playlists');
        self::assertSame(['6', '1', '5'], \array_column($this->list($first->json('data')), 'id'));
        $next = $first->json('links.next.href') ?? $first->json('links.next');
        self::assertIsString($next);
        self::assertSame(['3'], \array_column($this->data($next), 'id'));
        self::assertSame([['6', '1', '5'], ['6', '1'], [], []], $this->linkageOf($this->read('/api/tracks?include=playlists')));
        self::assertSame([], $this->resolve(ServableResourceWarmer::class)->warm());
    }

    #[Test]
    public function aGlobalScopeOfTheRowModelHidesARowFromBothEnds(): void
    {
        // Without its first row, playlist 1 lists the track by the second.
        PlaylistItem::addGlobalScope('kept', static fn(Builder $query): Builder => $query->where('ir_playlist_items.id', '!=', 1)->where('ir_playlist_items.id', '!=', 3));

        try {
            $data = $this->data('/api/tracks/1/playlists');
            self::assertSame(['1', '5', '6'], \array_column($data, 'id'));
            self::assertSame('duplicate', \data_get($data, '0.meta.pivot.note'));
            self::assertSame([], $this->data('/api/tracks?filter[playlistName]=Party'));
            self::assertSame(['2', '1'], \array_column($this->data('/api/playlists/1/relationships/items'), 'id'));
        } finally {
            PlaylistItem::clearBootedModels();
        }
    }

    #[Test]
    public function aCallerWhoMayNotListTheOwnersMayNotReadTheInverse(): void
    {
        $this->configure('inverse_rows.policy', ClosedPlaylistPolicy::class);

        $this->read('/api/tracks/1/playlists', 403);
        $this->read('/api/tracks/1/relationships/playlists', 403);
        self::assertNull($this->read('/api/tracks?include=playlists')->json('data.0.relationships.playlists.data'));

        // The inverse's own permission replaces that check.
        InverseCatalog::$fields['tracks'] = [Id::make(), Str::make('title'), InverseCatalog::playlists()->security(read: true)];
        $this->configure('inverse_rows.policy', ClosedPlaylistPolicy::class);
        self::assertSame(['1', '3', '5', '6'], \array_column($this->data('/api/tracks/1/playlists'), 'id'));
        self::assertSame([['1', '3', '5', '6'], ['1', '6'], [], []], $this->linkageOf($this->read('/api/tracks?include=playlists')));
    }

    #[Test]
    public function anApplicationsOwnProviderOfTheOwnersReadsThem(): void
    {
        InverseCatalog::$rows = InverseCatalog::bareItems();
        InverseCatalog::$fields['episodes'] = [Id::make()->uuid(), Str::make('title')];
        InverseCatalog::$fields['tracks'] = [Id::make(), Str::make('title'), InverseCatalog::playlists()];
        ScopedPlaylistProvider::$relatedReads = 0;
        $this->configure('inverse_rows.scoped', true);

        self::assertSame(['1', '3', '5', '6'], \array_column($this->data('/api/tracks/1/playlists'), 'id'));
        self::assertSame(['1', '3', '5', '6'], \array_column($this->data('/api/tracks/1/relationships/playlists'), 'id'));
        self::assertSame(2, ScopedPlaylistProvider::$relatedReads);
        self::assertSame([['1', '3', '5', '6'], ['1', '6'], [], []], $this->linkageOf($this->read('/api/tracks?include=playlists')));
        self::assertSame(3, ScopedPlaylistProvider::$relatedReads);
        self::assertSame(4, $this->read('/api/tracks?withCount=playlists', accept: self::PROFILED)->json('data.0.relationships.playlists.meta.total'));
        self::assertSame(4, ScopedPlaylistProvider::$relatedReads);
    }

    /**
     * Serves the catalog with `$relation` as the tracks' inverse.
     */
    private function withTracksPlaylists(BelongsToManyBuilder $relation): void
    {
        InverseCatalog::$fields['tracks'] = [Id::make(), Str::make('title'), $relation];
        $this->refreshApplication();
        $this->seedCatalog();
    }

    /**
     * The statements a read of `$uri` runs that contain `$part`, with identifiers in double
     * quotes whatever the database.
     *
     * @return list<string>
     */
    private function statements(string $uri, string $part): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->read($uri, accept: self::PROFILED);
        DB::disableQueryLog();

        return \array_values(\array_filter(
            \array_map(static fn(array $query): string => \str_replace('`', '"', $query['query']), DB::getQueryLog()),
            static fn(string $query): bool => \str_contains($query, $part),
        ));
    }

    protected function seedCatalog(): void
    {
        StoredKey::forgetColumnTypes();
        InverseCatalog::migrate();
    }

    protected function tearDown(): void
    {
        InverseCatalog::drop();
        parent::tearDown();
    }
}
