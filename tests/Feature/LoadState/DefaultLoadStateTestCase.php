<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature\LoadState;

use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\Tests\Fixtures\ThroughPivot\ThroughPivotServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

/**
 * What an application that binds no load state renders for a relation nothing asks for,
 * over tracks on playlists through pivot rows and albums holding tracks.
 *
 * @internal
 */
abstract class DefaultLoadStateTestCase extends Orchestra
{
    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [JsonApiServiceProvider::class, ThroughPivotServiceProvider::class];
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
        ThroughPivotServiceProvider::migrate();
    }

    /**
     * The relationship object `$relation` of the resource at `$uri`, or of each resource of
     * the collection there.
     *
     * @return list<array<mixed>>
     */
    protected function relationships(string $uri, string $relation): array
    {
        $response = $this->get($uri, ['Accept' => 'application/vnd.api+json']);
        self::assertSame(200, $response->getStatusCode(), $uri . ': ' . $response->getContent());
        $data = $response->json('data');
        self::assertIsArray($data);

        $found = [];
        foreach (\array_is_list($data) ? $data : [$data] as $resource) {
            $relationship = \data_get($resource, 'relationships.' . $relation);
            self::assertIsArray($relationship, $uri);
            self::assertArrayHasKey('links', $relationship, $uri);
            $found[] = $relationship;
        }
        self::assertNotSame([], $found);

        return $found;
    }

    protected function assertLinksOnly(string $uri, string $relation): void
    {
        foreach ($this->relationships($uri, $relation) as $relationship) {
            self::assertArrayNotHasKey('data', $relationship, $uri . ' ' . $relation);
        }
    }

    protected function assertRendersData(string $uri, string $relation): void
    {
        foreach ($this->relationships($uri, $relation) as $relationship) {
            self::assertArrayHasKey('data', $relationship, $uri . ' ' . $relation);
        }
    }
}
