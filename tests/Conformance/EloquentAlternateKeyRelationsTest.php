<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey\AkFixtures;
use haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey\AlternateKeyRelationsServiceProvider;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;

/**
 * Alternate-key types on Eloquent where a model serves two types, a relation method
 * constrains its rows, and a pivot holds the alternate key: filters compare the key of the
 * type a path names, linkage follows the relation method's own query, and writes store the
 * key the relation joins on.
 *
 * @internal
 */
#[CoversNothing]
final class EloquentAlternateKeyRelationsTest extends Orchestra
{
    #[Test]
    public function aRelationFilterComparesTheNamedTypesKeyWhenAModelServesTwoTypes(): void
    {
        // ak-albums.artist targets ak-artists (Id reads identifier); AkArtist also serves ak-artists-by-key.
        self::assertSame([AkFixtures::album(1), AkFixtures::album(5)], $this->sortedIds('/api/ak-albums?filter[artist]=' . AkFixtures::ADA));
    }

    #[Test]
    public function aPathEndingOnARelationComparesTheNamedTypesKey(): void
    {
        // ak-albums.artistIs targets ak-artists (Id reads identifier); AkArtist also serves ak-artists-by-key.
        self::assertSame([AkFixtures::album(1), AkFixtures::album(5)], $this->sortedIds('/api/ak-albums?filter[artistIs]=' . AkFixtures::ADA));
    }

    #[Test]
    public function aSetPathEndingOnARelationComparesTheNamedTypesKey(): void
    {
        // ak-albums.artistIn targets ak-artists (Id reads identifier); AkArtist also serves ak-artists-by-key.
        self::assertSame([AkFixtures::album(1), AkFixtures::album(5)], $this->sortedIds('/api/ak-albums?filter[artistIn]=' . AkFixtures::ADA));
    }

    #[Test]
    public function aPivotRelationFilterComparesTheNamedTypesKey(): void
    {
        // ak-albums.features targets ak-artists (Id reads identifier); AkArtist also serves ak-artists-by-key.
        self::assertSame([AkFixtures::album(2), AkFixtures::album(3)], $this->sortedIds('/api/ak-albums?filter[features]=' . AkFixtures::ADA));
    }

    #[Test]
    public function aFieldThroughARelationIgnoresTheSecondType(): void
    {
        // ak-albums.artistName targets ak-artists (Id reads identifier); AkArtist also serves ak-artists-by-key.
        self::assertSame([AkFixtures::album(1), AkFixtures::album(5)], $this->sortedIds('/api/ak-albums?filter[artistName]=' . 'Ada'));
    }

    #[Test]
    public function aSortThroughTheRelatedIdUsesTheNamedType(): void
    {
        self::assertSame([AkFixtures::album(4), AkFixtures::album(1), AkFixtures::album(5), AkFixtures::album(2), AkFixtures::album(6)], $this->ids('/api/ak-albums?filter[id]=' . \implode(',', \array_map(AkFixtures::album(...), [1, 2, 4, 5, 6])) . '&sort=artistId,title'));
    }

    #[Test]
    public function pivotRelatedCollectionIdFilterMatchesEitherCase(): void
    {
        // album 1 features artist 2 (BIX), whose identifier is stored in capitals.
        self::assertSame([AkFixtures::BIX], $this->ids('/api/ak-albums/' . AkFixtures::album(1) . '/features'));
        self::assertSame([AkFixtures::BIX], $this->ids('/api/ak-albums/' . AkFixtures::album(1) . '/features?filter[id]=' . AkFixtures::BIX));
    }

    #[Test]
    public function hasManyRelatedCollectionIdFilter(): void
    {
        self::assertSame([AkFixtures::album(1)], $this->ids('/api/ak-artists/' . AkFixtures::ADA . '/albums?filter[id]=' . AkFixtures::album(1)));
        self::assertSame(['2'], $this->ids('/api/ak-artists-by-key/2'));
    }

    #[Test]
    public function linkRowWriteNamingAMissingOrHiddenRowIsNotFound(): void
    {
        foreach (['0390a000-0000-7000-8000-0000000000ee', AkFixtures::HIDDEN, '2'] as $id) {
            foreach (['POST', 'PATCH'] as $method) {
                $r = $this->json($method, '/api/ak-playlists/2/relationships/entries', ['data' => [['type' => 'ak-artists', 'id' => $id]]], ['Accept' => 'application/vnd.api+json', 'CONTENT_TYPE' => 'application/vnd.api+json']);
                self::assertSame(404, $r->getStatusCode(), $method . ' ' . $id . ': ' . $r->getContent());
            }
        }
        self::assertSame(0, DB::table('ak_playlist_entries')->where('playlist_id', 2)->count());
    }

    #[Test]
    public function linkRowReplaceKeepsTheHiddenMember(): void
    {
        $r = $this->json('PATCH', '/api/ak-playlists/1/relationships/entries', ['data' => [['type' => 'ak-artists', 'id' => AkFixtures::ADA]]], ['Accept' => 'application/vnd.api+json', 'CONTENT_TYPE' => 'application/vnd.api+json']);
        self::assertContains($r->getStatusCode(), [200, 204], (string) $r->getContent());
        $rows = DB::table('ak_playlist_entries')->where('playlist_id', 1)->orderBy('id')->get(['entry_type', 'entry_id'])->map(static fn(object $row): string => $row->entry_type . ':' . $row->entry_id)->all();
        \sort($rows);
        self::assertSame(['ak-artists:1', 'ak-artists:3'], $rows);
    }

    #[Test]
    public function morphFiltersMatchAnUppercaseStoredUuid(): void
    {
        self::assertSame(['5'], $this->ids('/api/ak-plays?filter[subject][type]=ak-artists&filter[subject][id]=' . AkFixtures::BIX));
        self::assertSame(['1'], $this->ids('/api/ak-playlists?filter[entry][type]=ak-artists&filter[entry][id]=' . AkFixtures::BIX));
        self::assertSame(['5'], $this->ids('/api/ak-pins?filter[item][type]=ak-artists&filter[item][id]=' . AkFixtures::BIX));
        self::assertSame([], $this->ids('/api/ak-playlists?filter[entry][type]=ak-artists&filter[entry][id]=' . AkFixtures::HIDDEN));
    }

    #[Test]
    public function aDescendingSortThroughAHiddenTargetStillReads(): void
    {
        // Album 3's artist is hidden, so it sorts as null.
        self::assertCount(6, $this->ids('/api/ak-albums?sort=-artistId'));
    }

    #[Test]
    public function linkageHonoursTheRelationMethodsConstraint(): void
    {
        $get = fn(string $path): array => (array) $this->call('GET', $path, server: ['HTTP_ACCEPT' => 'application/vnd.api+json'])->json();
        // Without the include, linkage comes from the projection.
        $linkOnly = $get('/api/ak-curated-albums/' . AkFixtures::album(1));
        $included = $get('/api/ak-curated-albums/' . AkFixtures::album(1) . '?include=artist');
        $related = $get('/api/ak-curated-albums/' . AkFixtures::album(1) . '/artist');
        self::assertSame(['related' => null, 'included' => null, 'projected' => null], [
            'related' => $related['data']['id'] ?? null,
            'included' => $included['data']['relationships']['artist']['data']['id'] ?? null,
            'projected' => $linkOnly['data']['relationships']['artist']['data']['id'] ?? null,
        ]);
    }

    #[Test]
    public function aPivotWhoseRelatedKeyIsTheAlternateKeyStoresIt(): void
    {
        $r = $this->json('POST', '/api/ak-curated-albums/' . AkFixtures::album(1) . '/relationships/picks', ['data' => [['type' => 'ak-artists', 'id' => AkFixtures::ADA]]], ['Accept' => 'application/vnd.api+json', 'CONTENT_TYPE' => 'application/vnd.api+json']);
        self::assertContains($r->getStatusCode(), [200, 204], (string) $r->getContent());
        self::assertSame([AkFixtures::ADA], DB::table('ak_album_picks')->pluck('artist_identifier')->all());
    }

    #[Test]
    public function pivotLinkageRendersTheSameWhetherOrNotTheMembersLoad(): void
    {
        $get = fn(string $path): array => (array) $this->call('GET', $path, server: ['HTTP_ACCEPT' => 'application/vnd.api+json'])->json();
        $only = $get('/api/ak-curated-albums/' . AkFixtures::album(1))['data']['relationships']['credited']['data'] ?? 'missing';
        $inc = $get('/api/ak-curated-albums/' . AkFixtures::album(1) . '?include=credited')['data']['relationships']['credited']['data'] ?? 'missing';
        $list = $get('/api/ak-curated-albums')['data'][0]['relationships']['credited']['data'] ?? 'missing';
        $rel = $get('/api/ak-curated-albums/' . AkFixtures::album(1) . '/relationships/credited')['data'] ?? 'missing';
        self::assertSame(\json_encode($inc), \json_encode($only));
        self::assertSame(\json_encode($inc), \json_encode($list));
        self::assertSame(\json_encode($inc), \json_encode($rel));
        self::assertSame('[{"type":"ak-artists","id":"1190a000-0000-7000-8000-00000000000b","meta":{"pivot":{"role":"producer"}}},{"type":"ak-artists","id":"0090a000-0000-7000-8000-00000000000c","meta":{"pivot":{"role":"mixer"}}}]', \json_encode($inc));
    }

    #[Test]
    public function anAtomicBatchAddsUpdatesAndLinksByAlternateKey(): void
    {
        $operations = [
            ['op' => 'add', 'data' => ['type' => 'ak-albums', 'lid' => 'new', 'attributes' => ['title' => 'Batch'], 'relationships' => ['artist' => ['data' => ['type' => 'ak-artists', 'id' => \strtoupper(AkFixtures::ADA)]]]]],
            ['op' => 'update', 'ref' => ['type' => 'ak-artists', 'id' => AkFixtures::BIX], 'data' => ['type' => 'ak-artists', 'id' => AkFixtures::BIX, 'attributes' => ['name' => 'Bixby']]],
            ['op' => 'update', 'ref' => ['type' => 'ak-albums', 'lid' => 'new', 'relationship' => 'features'], 'data' => [['type' => 'ak-artists', 'id' => AkFixtures::CY]]],
        ];
        $ext = 'application/vnd.api+json; ext="https://jsonapi.org/ext/atomic"';
        $response = $this->call('POST', '/api/operations', server: ['HTTP_ACCEPT' => $ext, 'CONTENT_TYPE' => $ext], content: (string) \json_encode(['atomic:operations' => $operations]));
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $created = $response->json('atomic:results.0.data.id');
        self::assertIsString($created);
        self::assertSame(AkFixtures::ADA, $response->json('atomic:results.0.data.relationships.artist.data.id'));
        self::assertSame('Bixby', DB::table('ak_artists')->where('id', 2)->value('name'));
        $album = DB::table('ak_albums')->where('identifier', $created)->first();
        self::assertNotNull($album);
        self::assertEquals(1, $album->artist_id ?? null);
        self::assertEquals([4], DB::table('ak_album_features')->where('album_id', $album->id ?? 0)->pluck('artist_id')->all());
    }

    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [JsonApiServiceProvider::class, AlternateKeyRelationsServiceProvider::class];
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
        $config->set('jsonapi.atomic_operations.enabled', true);
    }

    protected function defineDatabaseMigrations(): void
    {
        AlternateKeyRelationsServiceProvider::migrate();
    }

    /**
     * @return list<string>
     */
    private function sortedIds(string $path): array
    {
        $ids = $this->ids($path);
        \sort($ids);

        return $ids;
    }

    /**
     * @return list<string>
     */
    private function ids(string $path): array
    {
        $response = $this->call('GET', $path, server: ['HTTP_ACCEPT' => 'application/vnd.api+json']);
        self::assertSame(200, $response->getStatusCode(), $path . ': ' . $response->getContent());
        $data = $response->json('data');
        if (!\is_array($data)) {
            return [];
        }
        if (\is_string($data['id'] ?? null)) {
            return [$data['id']];
        }

        return \array_values(\array_map(static fn(mixed $row): string => \is_array($row) && \is_string($row['id'] ?? null) ? $row['id'] : '', $data));
    }
}
