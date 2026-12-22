<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use haddowg\JsonApiLaravel\DataProvider\DanglingStoredPair;
use haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey\AkFavourites;
use haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey\AkFixtures;
use haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey\AlternateKeyServiceProvider;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;

/**
 * {@see AlternateKeyConformanceTestCase} against the reference Eloquent provider over
 * in-memory SQLite, where a global scope hides the artist named `Hidden`, plus the
 * queries the linkage costs and what the tables store.
 *
 * @internal
 */
#[CoversNothing]
final class EloquentAlternateKeyConformanceTest extends AlternateKeyConformanceTestCase
{
    #[Test]
    public function theFixtureKeepsPrimaryKeysApartFromIdentifiers(): void
    {
        self::assertSame(\strtoupper(AkFixtures::BIX), DB::table('ak_artists')->where('id', 2)->value('identifier'));
        self::assertEquals('2', DB::table('ak_plays')->where('id', 2)->value('subject_id'));
    }

    #[Test]
    public function linkageProjectsEachRelationOncePerPage(): void
    {
        $statements = $this->statementsOf('/api/ak-albums');
        // The artist to-one renders from one projection of the keys under the scope; the
        // features' window and its rows read as they do for any type.
        $projections = \array_values(\array_filter($statements, static fn(string $sql): bool => \str_starts_with($sql, 'select ak_artists.id, ak_artists.identifier from ak_artists')));
        self::assertCount(1, $projections, \implode("\n", $statements));
        self::assertStringContainsString('name <> ?', $projections[0], 'the projection reads under the scope');
        self::assertCount(1, \array_filter($statements, static fn(string $sql): bool => \str_starts_with($sql, 'select * from ak_artists')), \implode("\n", $statements));

        $plays = $this->statementsOf('/api/ak-plays');
        $albumReads = \array_values(\array_filter($plays, static fn(string $sql): bool => \str_contains($sql, 'from ak_albums')));
        self::assertCount(2, $albumReads, 'one read for the album linkage and one for the subject pairs: ' . \implode("\n", $plays));
        foreach ($albumReads as $sql) {
            self::assertStringNotContainsString('select *', $sql, 'the linkage reads the keys only');
        }
    }

    #[Test]
    public function theScopeHidesARowFromLookupsFiltersLinkageAndIncludes(): void
    {
        self::assertSame(404, $this->handle('/api/ak-artists/' . AkFixtures::HIDDEN)->getStatusCode());
        self::assertSame($this->sorted([AkFixtures::ADA, AkFixtures::CY]), $this->sorted($this->ids('/api/ak-artists?filter[id]=' . AkFixtures::ADA . ',' . AkFixtures::CY . ',' . AkFixtures::HIDDEN)));

        $third = $this->data('/api/ak-albums/' . AkFixtures::album(3));
        self::assertNull($this->linkage($third, 'artist'));
        self::assertSame([['type' => 'ak-artists', 'id' => AkFixtures::ADA]], $this->linkage($third, 'features'));
        self::assertNull($this->linkage($this->rows('/api/ak-albums')[AkFixtures::album(3)] ?? [], 'artist'));
        self::assertNull($this->document('/api/ak-albums/' . AkFixtures::album(3) . '/artist')['data'] ?? null);
        self::assertNotContains('ak-artists:' . AkFixtures::HIDDEN, $this->includedKeys($this->document('/api/ak-albums?include=artist,features')));

        self::assertNull($this->linkage($this->rows('/api/ak-plays')['4'] ?? [], 'subject'));
        self::assertNull($this->linkage($this->rows('/api/ak-pins')['4'] ?? [], 'item'));
        self::assertSame(
            ['ak-albums:' . AkFixtures::album(1), 'ak-artists:' . AkFixtures::BIX],
            $this->sorted($this->keysOf($this->listLinkage($this->data('/api/ak-playlists/1'), 'entries'))),
        );
        self::assertSame([], $this->ids('/api/ak-plays?filter[subject][type]=ak-artists&filter[subject][id]=' . AkFixtures::HIDDEN));
    }

    #[Test]
    public function theScopeAdmitsADecodedAlternateKeyAPairStores(): void
    {
        self::assertSame(['6'], $this->ids('/api/ak-pins?filter[item][type]=ak-venues'));
        self::assertNull($this->linkage($this->rows('/api/ak-pins')['7'] ?? [], 'item'));
        self::assertSame(['7'], $this->ids('/api/ak-plays?filter[subject][type]=ak-venues'));
    }

    #[Test]
    public function aPairNamingAPrimaryKeyNoRowHoldsIsAServerError(): void
    {
        DB::table('ak_plays')->insert(['id' => 9, 'subject_type' => 'ak-artists', 'subject_id' => '99']);
        DB::table('ak_playlists')->insert(['id' => 3, 'name' => 'Dangling']);
        DB::table('ak_playlist_entries')->insert(['playlist_id' => 3, 'entry_type' => 'ak-artists', 'entry_id' => '99']);

        foreach (['/api/ak-plays/9', '/api/ak-plays?include=subject', '/api/ak-plays/9/subject', '/api/ak-playlists/3', '/api/ak-playlists/3/relationships/entries', '/api/ak-playlists/3?include=entries'] as $path) {
            self::assertSame(500, $this->handle($path)->getStatusCode(), $path);
        }

        $this->withoutExceptionHandling();
        $this->expectException(DanglingStoredPair::class);
        $this->expectExceptionMessage('Relation "subject" of type "ak-plays" stores a pair naming the "ak-artists" primary key "99", which no row holds, so it has no id to render. Fix or remove the stored pair.');
        $this->handle('/api/ak-plays/9');
    }

    #[Test]
    public function aQueriedPairNamingAPrimaryKeyNoRowHoldsIsAServerError(): void
    {
        AkFavourites::$extra = ['2' => [['ak-artists', '99']]];
        try {
            self::assertSame(500, $this->handle('/api/ak-playlists/2/relationships/favourites')->getStatusCode());
            self::assertSame(500, $this->handle('/api/ak-playlists/2/favourites')->getStatusCode());

            $this->withoutExceptionHandling();
            $this->expectException(DanglingStoredPair::class);
            $this->expectExceptionMessage('Relation "favourites" of type "ak-playlists" stores a pair naming the "ak-artists" primary key "99", which no row holds');
            $this->handle('/api/ak-playlists/2/relationships/favourites');
        } finally {
            AkFavourites::$extra = [];
        }
    }

    #[Test]
    public function aPairNamingAHiddenRowIsLeftOutWithoutAnError(): void
    {
        // Play 4 and the third entry of playlist 1 name the hidden artist, which exists.
        self::assertNull($this->linkage($this->data('/api/ak-plays/4'), 'subject'));
        self::assertNotContains('ak-artists:' . AkFixtures::HIDDEN, $this->keysOf($this->listLinkage($this->data('/api/ak-playlists/1'), 'entries')));
        self::assertSame(200, $this->handle('/api/ak-playlists/1?include=entries')->getStatusCode());
        self::assertSame(200, $this->handle('/api/ak-plays/4/subject')->getStatusCode());
    }

    #[Test]
    public function aWriteCannotLinkAHiddenRowAndAReplaceKeepsIt(): void
    {
        $third = '/api/ak-albums/' . AkFixtures::album(3);
        $response = $this->handle('/api/ak-albums', 'POST', ['data' => [
            'type' => 'ak-albums',
            'attributes' => ['title' => 'Nope'],
            'relationships' => ['artist' => ['data' => ['type' => 'ak-artists', 'id' => AkFixtures::HIDDEN]]],
        ]]);
        self::assertSame(404, $response->getStatusCode(), (string) $response->getContent());

        $response = $this->handle($third . '/relationships/features', 'PATCH', ['data' => [['type' => 'ak-artists', 'id' => AkFixtures::CY]]]);
        self::assertContains($response->getStatusCode(), [200, 204], (string) $response->getContent());
        self::assertSame([AkFixtures::CY], $this->ids($third . '/relationships/features'));
        $features = DB::table('ak_album_features')->where('album_id', 3)->orderBy('artist_id')->pluck('artist_id')->map(static fn(mixed $key): string => \is_scalar($key) ? (string) $key : '')->all();
        self::assertSame(['3', '4'], $features, 'the hidden member stays');
    }

    protected function assertStoredPair(string $table, int $row, string $column, int|string $primaryKey, string $wireId): void
    {
        self::assertEquals((string) $primaryKey, DB::table($table)->where('id', $row)->value($column));
    }

    protected function assertStoredEntries(int $playlist, array $entries): void
    {
        $rows = DB::table('ak_playlist_entries')->where('playlist_id', $playlist)->orderBy('id')->get(['entry_type', 'entry_id'])
            ->map(static fn(object $row): array => [(string) ($row->entry_type ?? ''), (string) ($row->entry_id ?? '')])->all();
        self::assertSame(\array_map(static fn(array $entry): array => [$entry[0], $entry[1]], $entries), $rows);
    }

    protected function store(): string
    {
        return 'eloquent';
    }

    /**
     * @param \Illuminate\Foundation\Application $app
     */
    protected function defineEnvironment($app): void
    {
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $app['config'];
        $config->set('database.default', 'testing');
        $config->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    }

    protected function defineDatabaseMigrations(): void
    {
        AlternateKeyServiceProvider::migrate();
    }

    /**
     * The lower-cased SQL each statement of a request ran, without identifier quotes.
     *
     * @return list<string>
     */
    private function statementsOf(string $path): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $response = $this->handle($path);
        DB::disableQueryLog();
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        return \array_map(static fn(array $entry): string => \str_replace(['"', '`'], '', \strtolower($entry['query'])), DB::getQueryLog());
    }
}
