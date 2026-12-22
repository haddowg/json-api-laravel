<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey\AkFixtures;
use haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey\AkScopedArtistsProvider;
use haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey\AlternateKeyServiceProvider;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;

/**
 * Albums and artists whose ids are alternate keys, with artists served by an application's
 * own provider that hides one more artist: the page's to-one batch is keyed by each album's
 * rendered id, so every album takes its answer from the one batch.
 *
 * @internal
 */
#[CoversNothing]
final class EloquentAlternateKeyScopingProviderTest extends Orchestra
{
    private AkScopedArtistsProvider $artists;

    #[Test]
    public function aPageOfToOnesIsAnsweredByOneBatchKeyedByTheRenderedId(): void
    {
        $response = $this->call('GET', '/api/ak-albums', server: ['HTTP_ACCEPT' => 'application/vnd.api+json']);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $artists = [];
        foreach ((array) $response->json('data') as $index => $album) {
            $id = $response->json('data.' . $index . '.id');
            self::assertIsString($id);
            $artists[$id] = $response->json('data.' . $index . '.relationships.artist.data.id');
        }
        self::assertSame([
            AkFixtures::album(1) => AkFixtures::ADA,
            AkFixtures::album(2) => AkFixtures::BIX,
            AkFixtures::album(3) => null,
            AkFixtures::album(4) => null,
            AkFixtures::album(5) => AkFixtures::ADA,
            AkFixtures::album(6) => AkFixtures::BIX,
        ], $artists);
        self::assertSame(['artist'], \array_values(\array_filter($this->artists->batches, static fn(string $name): bool => $name === 'artist')), 'one batch for the page');
        self::assertSame(0, $this->artists->fetches, 'no album reads its artist alone');
    }

    #[Test]
    public function anIncludeRendersTheBatchedTargets(): void
    {
        $response = $this->call('GET', '/api/ak-albums?include=artist', server: ['HTTP_ACCEPT' => 'application/vnd.api+json']);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $included = \array_map(static fn(mixed $row): mixed => \is_array($row) ? $row['id'] ?? null : null, (array) $response->json('included'));
        \sort($included);
        self::assertSame([AkFixtures::ADA, AkFixtures::BIX], $included);
        self::assertSame(0, $this->artists->fetches);
    }

    #[Test]
    public function aPairHoldingAPrimaryKeyRendersTheAlternateKeyThroughTheWrappedProvider(): void
    {
        $response = $this->call('GET', '/api/ak-plays/1', server: ['HTTP_ACCEPT' => 'application/vnd.api+json']);
        self::assertSame(['type' => 'ak-artists', 'id' => AkFixtures::ADA], $response->json('data.relationships.subject.data'), (string) $response->getContent());
    }

    #[Test]
    public function aLinkRowWriteStoresThePrimaryKeyThroughTheWrappedProvider(): void
    {
        $response = $this->json('PATCH', '/api/ak-playlists/2/relationships/entries', ['data' => [['type' => 'ak-artists', 'id' => AkFixtures::ADA]]], ['Accept' => 'application/vnd.api+json', 'CONTENT_TYPE' => 'application/vnd.api+json']);
        self::assertContains($response->getStatusCode(), [200, 204], (string) $response->getContent());
        self::assertSame(['1'], DB::table('ak_playlist_entries')->where('playlist_id', 2)->pluck('entry_id')->map(static fn(mixed $value): string => \is_scalar($value) ? (string) $value : '')->all());
    }

    #[Test]
    public function translationMapsKeysOnlyAndTheWrappingProviderStillHidesARow(): void
    {
        // A play and a playlist entry naming Cy, whom the Eloquent provider serves but the
        // application's provider hides, by primary key.
        DB::table('ak_plays')->insert(['id' => 8, 'subject_type' => 'ak-artists', 'subject_id' => '4']);
        DB::table('ak_playlists')->insert(['id' => 3, 'name' => 'Cy only']);
        DB::table('ak_playlist_entries')->insert(['playlist_id' => 3, 'entry_type' => 'ak-artists', 'entry_id' => '4']);
        $get = fn(string $path): mixed => $this->call('GET', $path, server: ['HTTP_ACCEPT' => 'application/vnd.api+json'])->assertOk()->json();
        $ids = static fn(mixed $document): array => \array_map(static fn(mixed $row): mixed => \is_array($row) ? $row['id'] ?? null : null, \is_array($document) && \is_array($document['data'] ?? null) ? $document['data'] : []);

        // Stored-pair linkage and includes.
        self::assertNull($this->call('GET', '/api/ak-plays/8', server: ['HTTP_ACCEPT' => 'application/vnd.api+json'])->json('data.relationships.subject.data'));
        $included = $get('/api/ak-plays?include=subject&filter[id]=1,8');
        self::assertSame([AkFixtures::ADA], \array_map(static fn(mixed $row): mixed => \is_array($row) ? $row['id'] ?? null : null, \is_array($included) && \is_array($included['included'] ?? null) ? $included['included'] : []));
        self::assertSame([], $this->call('GET', '/api/ak-playlists/3', server: ['HTTP_ACCEPT' => 'application/vnd.api+json'])->json('data.relationships.entries.data'));
        self::assertSame([], $this->call('GET', '/api/ak-playlists/3?include=entries', server: ['HTTP_ACCEPT' => 'application/vnd.api+json'])->json('included') ?? []);

        // WhereMorph filters.
        self::assertSame([], $ids($get('/api/ak-plays?filter[subject][type]=ak-artists&filter[subject][id]=' . AkFixtures::CY)));
        self::assertNotContains('8', $ids($get('/api/ak-plays?filter[subject][type]=ak-artists')));
        self::assertSame([], $ids($get('/api/ak-playlists?filter[entry][type]=ak-artists&filter[entry][id]=' . AkFixtures::CY)));

        // Writes naming the hidden row are not found, and store nothing.
        $headers = ['Accept' => 'application/vnd.api+json', 'CONTENT_TYPE' => 'application/vnd.api+json'];
        self::assertSame(404, $this->json('PATCH', '/api/ak-playlists/2/relationships/entries', ['data' => [['type' => 'ak-artists', 'id' => AkFixtures::CY]]], $headers)->getStatusCode());
        self::assertSame(0, DB::table('ak_playlist_entries')->where('playlist_id', 2)->count());
        self::assertSame(404, $this->json('PATCH', '/api/ak-plays/6/relationships/subject', ['data' => ['type' => 'ak-artists', 'id' => AkFixtures::CY]], $headers)->getStatusCode());
        self::assertNull(DB::table('ak_plays')->where('id', 6)->value('subject_id'));
    }

    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [JsonApiServiceProvider::class, AlternateKeyServiceProvider::class];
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

        $this->artists = new AkScopedArtistsProvider(new EloquentDataProvider(AlternateKeyServiceProvider::MODELS));
        JsonApi::provider($this->artists, priority: -64);
    }

    protected function defineDatabaseMigrations(): void
    {
        AlternateKeyServiceProvider::migrate();
    }
}
