<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature;

use haddowg\JsonApi\OpenApi\OpenApiProjector;
use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\OpenApi\DocumentFactory;
use haddowg\JsonApiLaravel\OpenApi\Metadata\MetadataSource;
use haddowg\JsonApiLaravel\Tests\Fixtures\OpenApiPrune\AccountsOverviewDecorator;
use haddowg\JsonApiLaravel\Tests\Support\PinsCatalogClock;
use haddowg\JsonApiLaravel\Tests\Support\SchemaReachability;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use Workbench\App\MusicCatalog\Providers\MusicCatalogEloquentServiceProvider;
use Workbench\App\MusicCatalog\Support\CatalogConfig;

/**
 * The document drops the schema components nothing references, after the build-time
 * decorators have run. The music catalog's `accounts` singleton serves no collection
 * endpoint, so the projector's `AccountsCollection` goes unless a decorator's path
 * references it, and `reissues`, only an action's document input, leaves no component.
 *
 * @internal
 */
#[CoversNothing]
final class OpenApiPruneAfterDecoratorsTest extends Orchestra
{
    use PinsCatalogClock;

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
    }

    #[Test]
    public function aSchemaNoOperationUsesIsDropped(): void
    {
        $metadata = $this->metadata();
        $projected = (new OpenApiProjector())->projectUnpruned($metadata->forServer('default'))->document->components->schemas;
        self::assertArrayHasKey('AccountsCollection', $projected);

        $schemas = (new DocumentFactory($metadata))->forServer()->components->schemas;

        self::assertArrayNotHasKey('AccountsCollection', $schemas);
        self::assertArrayNotHasKey('ReissuesResource', $schemas);
        // A type with an operation of its own keeps its resource object.
        self::assertArrayHasKey('AccountsResource', $schemas);
    }

    #[Test]
    public function neitherServersDocumentCarriesASchemaNothingReaches(): void
    {
        $metadata = $this->metadata();
        $factory = new DocumentFactory($metadata);

        foreach (['default', 'admin'] as $server) {
            self::assertSame([], SchemaReachability::unreached($factory->forServer($server)->toArray(), $metadata->forServer($server)), $server);
        }
    }

    #[Test]
    public function aBuildTimeDecoratorsReferenceKeepsTheSchemaAndWhatItReferences(): void
    {
        $document = (new DocumentFactory($this->metadata(), decorators: [new AccountsOverviewDecorator()]))->forServer();
        $schemas = $document->components->schemas;

        self::assertArrayHasKey('AccountsCollection', $schemas);
        // Every reference in the kept schema resolves.
        $encoded = (string) \json_encode($document->toArray());
        \preg_match_all('~#\\\\/components\\\\/schemas\\\\/([A-Za-z0-9_]+)~', $encoded, $matches);
        self::assertSame([], \array_values(\array_diff(\array_unique($matches[1]), \array_map(\strval(...), \array_keys($schemas)))));
        // A schema the decorator did not reference is still dropped.
        self::assertArrayNotHasKey('ReissuesDocument', $schemas);
        // A schema the decorator added is the application's own, referenced or not.
        self::assertArrayHasKey('Glossary', $schemas);
    }

    private function metadata(): MetadataSource
    {
        $metadata = $this->app?->make(MetadataSource::class);
        self::assertInstanceOf(MetadataSource::class, $metadata);

        return $metadata;
    }
}
