<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature\MusicCatalog;

use haddowg\JsonApiLaravel\DataProvider\DataProviderRegistry;
use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\Tests\Fixtures\FederatedLeads\RecordingOwnersTransport;
use haddowg\JsonApiLaravel\Tests\Support\PinsCatalogClock;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Workbench\App\MusicCatalog\Providers\MusicCatalogEloquentServiceProvider;
use Workbench\App\MusicCatalog\Support\CatalogConfig;
use Workbench\Database\Seeders\McCatalogSeeder;

/**
 * A local Eloquent include tree runs the same queries, in the same order, and renders the
 * same document whether or not a provider that defers its reads is registered. The music
 * catalogue is booted once with the default server alone, and once with the admin server's
 * remote types registered, which adds the remote provider to the registry.
 *
 * @internal
 */
#[CoversNothing]
#[Group('federation')]
#[Group('spec:fetching-includes')]
final class EloquentLocalIncludesUnderFederationTest extends Orchestra
{
    use PinsCatalogClock;

    private bool $federated = false;

    /**
     * @return iterable<string, array{string}>
     */
    public static function includeTrees(): iterable
    {
        yield 'a to-one' => ['/api/tracks?include=album'];
        yield 'a to-many' => ['/api/albums?include=tracks'];
        yield 'several relations' => ['/api/albums?include=artist,tracks,tracklist'];
        yield 'a many-to-many' => ['/api/playlists?include=tracks,orderedTracks'];
        yield 'two levels' => ['/api/tracks?include=album.artist,album.tracks,playlists'];
        yield 'a to-many of a to-many' => ['/api/artists?include=albums.tracks'];
        yield 'linkage alone' => ['/api/albums'];
        yield 'one resource' => ['/api/albums/1?include=artist,tracks'];
    }

    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [JsonApiServiceProvider::class, MusicCatalogEloquentServiceProvider::class];
    }

    /**
     * @param \Illuminate\Foundation\Application $app
     */
    protected function defineEnvironment($app): void
    {
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $app['config'];
        CatalogConfig::apply($config);
        $config->set('database.default', 'testing');
        $config->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]);

        if ($this->federated) {
            $config->set('jsonapi.federation.transport', RecordingOwnersTransport::class);
            $app->singleton(RecordingOwnersTransport::class);
        } else {
            $config->set('jsonapi.servers', ['default' => CatalogConfig::servers()['default']]);
            $config->set('jsonapi.federation.remote_types', []);
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalog();
    }

    #[Test]
    #[DataProvider('includeTrees')]
    public function a_local_tree_runs_the_same_queries_and_renders_the_same_document(string $path): void
    {
        self::assertFalse($this->registry()->hasDeferringProvider());
        [$plainStatus, $plainBody, $plainQueries] = $this->capture($path);
        self::assertSame(200, $plainStatus, $plainBody);
        self::assertNotSame([], $plainQueries);

        $this->federated = true;
        $this->refreshApplication();
        $this->seedCatalog();
        self::assertTrue($this->registry()->hasDeferringProvider(), 'the federated application registers the remote provider');

        [$federatedStatus, $federatedBody, $federatedQueries] = $this->capture($path);

        self::assertSame($plainStatus, $federatedStatus);
        self::assertSame($plainQueries, $federatedQueries);
        self::assertSame($plainBody, $federatedBody);
        $transport = $this->app?->make(RecordingOwnersTransport::class);
        self::assertInstanceOf(RecordingOwnersTransport::class, $transport);
        self::assertSame(0, $transport->calls);
    }

    private function seedCatalog(): void
    {
        Artisan::call('migrate', ['--path' => \dirname(__DIR__, 3) . '/workbench/database/migrations', '--realpath' => true]);
        (new McCatalogSeeder())->run();
        $this->setUpPinsCatalogClock();
    }

    /**
     * @return array{int, string, list<array{string, array<mixed>}>}
     */
    private function capture(string $path): array
    {
        $connection = DB::connection();
        $connection->flushQueryLog();
        $connection->enableQueryLog();

        $response = $this->get($path, ['Accept' => 'application/vnd.api+json']);

        $queries = [];
        foreach ($connection->getQueryLog() as $entry) {
            $queries[] = [$entry['query'], $entry['bindings']];
        }
        $connection->disableQueryLog();

        return [$response->getStatusCode(), (string) $response->getContent(), $queries];
    }

    private function registry(): DataProviderRegistry
    {
        $registry = $this->app?->make(DataProviderRegistry::class);
        self::assertInstanceOf(DataProviderRegistry::class, $registry);

        return $registry;
    }
}
