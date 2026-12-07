<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature\Federation;

use haddowg\JsonApiLaravel\DataProvider\DataProviderRegistry;
use haddowg\JsonApiLaravel\DataProvider\RemoteDataProvider;
use haddowg\JsonApiLaravel\Federation\ApplicationRequestHandler;
use haddowg\JsonApiLaravel\Federation\CaptureFederationContext;
use haddowg\JsonApiLaravel\Federation\FederationConfig;
use haddowg\JsonApiLaravel\Federation\RemoteTypeRegistry;
use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use Illuminate\Container\Container;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use Nyholm\Psr7\ServerRequest;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use Workbench\App\MusicCatalog\Providers\MusicCatalogEloquentServiceProvider;
use Workbench\App\MusicCatalog\Support\CatalogConfig;

/**
 * The federation services join an application only once a server registers a remote type,
 * and the configuration is checked before any remote read.
 *
 * @internal
 */
#[CoversNothing]
final class FederationWiringTest extends Orchestra
{
    private bool $federated = true;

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
        if (!$this->federated) {
            // The admin server's users relate to favorites, so without them it is left out.
            $config->set('jsonapi.servers', ['default' => CatalogConfig::servers()['default']]);
            $config->set('jsonapi.federation.remote_types', []);
        }
    }

    #[Test]
    public function an_application_with_remote_types_captures_the_forwarded_headers_and_reads_through_the_remote_provider(): void
    {
        self::assertContains(CaptureFederationContext::class, $this->routeMiddleware('jsonapi.admin.users.show'));
        self::assertContains(CaptureFederationContext::class, $this->routeMiddleware('jsonapi.albums.show'));
        $types = $this->app?->make(RemoteTypeRegistry::class);
        self::assertInstanceOf(RemoteTypeRegistry::class, $types);
        self::assertInstanceOf(RemoteDataProvider::class, $types->on('admin', fn(): object => $this->providers()->forType('favorites')));
        self::assertNotInstanceOf(RemoteDataProvider::class, $types->on('default', fn(): object => $this->providers()->forType('favorites')));
    }

    #[Test]
    public function an_application_without_remote_types_is_unchanged(): void
    {
        $this->federated = false;
        $this->refreshApplication();

        self::assertNotContains(CaptureFederationContext::class, $this->routeMiddleware('jsonapi.albums.show'));
        self::assertFalse($this->app?->resolved(RemoteDataProvider::class));
        self::assertNotInstanceOf(RemoteDataProvider::class, $this->providers()->forType('favorites'));
    }

    #[Test]
    public function an_owner_entry_needs_exactly_one_of_a_base_uri_and_a_handler(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('jsonapi.federation.owners.catalog needs exactly one of base_uri and handler.');

        FederationConfig::owners(['owners' => ['catalog' => ['base_uri' => 'https://catalog.internal', 'handler' => 'App\Owner']]]);
    }

    #[Test]
    public function every_owner_a_descriptor_names_must_be_configured(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('The remote type "favorites" is owned by "catalog", which jsonapi.federation.owners does not configure.');

        $this->app?->make('config')->set('jsonapi.federation.owners', []);
        $this->app?->forgetInstance(RemoteDataProvider::class);
        $this->app?->make(RemoteDataProvider::class);
    }

    #[Test]
    public function a_remote_types_entry_must_name_a_configured_server(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('jsonapi.federation.remote_types names the server "billing", which is not configured.');

        (new RemoteTypeRegistry(['billing' => [__FILE__]], ['default', 'admin']))->servers();
    }

    #[Test]
    public function an_in_process_owner_is_never_the_application_handling_the_request(): void
    {
        $app = $this->app;
        self::assertNotNull($app);
        $handler = new ApplicationRequestHandler($app);

        try {
            $handler->handle(new ServerRequest('GET', '/favorites'));
            self::fail('The application handling the request was refused.');
        } catch (\LogicException $exception) {
            self::assertStringContainsString('Serve an in-process owner from an application instance of its own.', $exception->getMessage());
        }

        self::assertSame($app, Container::getInstance(), 'the global container is put back');
    }

    private function providers(): DataProviderRegistry
    {
        $registry = $this->app?->make(DataProviderRegistry::class);
        self::assertInstanceOf(DataProviderRegistry::class, $registry);

        return $registry;
    }

    /**
     * @return list<string>
     */
    private function routeMiddleware(string $name): array
    {
        $route = Router::getRoutes()->getByName($name);
        self::assertInstanceOf(Route::class, $route);

        return \array_values(\array_filter($route->middleware(), \is_string(...)));
    }
}
