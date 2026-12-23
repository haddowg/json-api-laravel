<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature\MusicCatalog;

use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\Tests\Support\PinsCatalogClock;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use Workbench\App\MusicCatalog\Providers\MusicCatalogEloquentServiceProvider;
use Workbench\App\MusicCatalog\Support\Fixtures;
use Workbench\Database\Seeders\McCatalogSeeder;

/**
 * The Eloquent arm of the music-catalog smoke suite: the full domain served over the
 * reference {@see \haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider} against
 * a migrated + seeded in-memory SQLite database.
 *
 * @internal
 */
#[CoversNothing]
final class EloquentMusicCatalogSmokeTest extends MusicCatalogSmokeTestCase
{
    use PinsCatalogClock;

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

    protected function setUp(): void
    {
        parent::setUp();
        (new McCatalogSeeder())->run();
    }

    public function test_a_filter_through_the_pivot_row_reads_its_pivot_field(): void
    {
        // Track 1 was added on 1 January, track 2 on 2 January.
        $playlist = '/api/playlists/' . Fixtures::PLAYLIST_ONE;

        $related = $this->fetch($playlist . '/orderedTracks?filter[addedAt][min]=2024-01-01T12:00:00Z')->assertOk();
        self::assertSame(['2'], \array_column((array) $related->json('data'), 'id'));

        $relationship = $this->fetch($playlist . '/relationships/orderedTracks?filter[addedAt][max]=2024-01-01T12:00:00Z')->assertOk();
        self::assertSame(['1'], \array_column((array) $relationship->json('data'), 'id'));

        $included = $this->get(
            $playlist . '?include=orderedTracks&relatedQuery[orderedTracks][filter][addedAt][min]=2024-01-01T12:00:00Z',
            ['Accept' => self::MEDIA_TYPE . ';profile="https://haddowg.github.io/json-api/profiles/relationship-queries/"'],
        )->assertOk();
        self::assertSame(['2'], \array_column((array) $included->json('data.relationships.orderedTracks.data'), 'id'));
    }

    /**
     * Each writable type's smallest valid create, with the stored defaults it answers with.
     *
     * @return iterable<string, array{string, array<string, mixed>, array<string, mixed>}>
     */
    public static function minimalCreates(): iterable
    {
        yield 'tracks' => ['/api/tracks', ['type' => 'tracks', 'attributes' => ['title' => 'Minimal', 'trackNumber' => 1, 'genres' => ['rock']]], ['durationSeconds' => 0, 'explicit' => false, 'previewOffset' => null]];
        yield 'albums' => ['/api/albums', ['type' => 'albums', 'attributes' => ['title' => 'Minimal']], ['releasedAt' => null, 'explicit' => false, 'status' => 'released', 'releaseInfo' => null]];
        yield 'artists' => ['/api/artists', ['type' => 'artists', 'attributes' => ['name' => 'Minimal']], ['slug' => 'minimal', 'trackCount' => 0, 'website' => null]];
        yield 'playlists' => ['/api/playlists', ['type' => 'playlists', 'attributes' => ['title' => 'Minimal']], ['slug' => 'minimal', 'public' => false]];
        yield 'products' => ['/api/products', ['type' => 'products', 'attributes' => ['name' => 'Minimal']], []];
        yield 'favorites' => ['/api/favorites', ['type' => 'favorites'], ['favoritedAt' => null]];
        yield 'releases' => ['/api/releases', ['type' => 'releases', 'attributes' => ['catalogNumber' => 'MIN-1']], ['format' => null, 'dimensions' => null]];
        yield 'devices' => ['/api/devices', ['type' => 'devices', 'attributes' => ['label' => 'Minimal']], []];
        yield 'genres' => ['/api/genres', ['type' => 'genres', 'id' => 'minimal', 'attributes' => ['name' => 'Minimal']], []];
        yield 'users' => ['/admin/users', ['type' => 'users', 'attributes' => ['email' => 'minimal@example.com', 'displayName' => 'Minimal', 'password' => 'longpassword1']], ['preferences' => [], 'birthDate' => null]];
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $defaults
     */
    #[DataProvider('minimalCreates')]
    public function test_a_create_with_only_the_required_members_stores_the_defaults(string $uri, array $data, array $defaults): void
    {
        $response = $this->write('POST', $uri, ['data' => $data])->assertStatus(201);

        foreach ($defaults as $name => $value) {
            $response->assertJsonPath('data.attributes.' . $name, $value);
        }
    }
}
