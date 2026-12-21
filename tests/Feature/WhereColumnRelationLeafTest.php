<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature;

use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\Routing\RouteRegistrar;
use haddowg\JsonApiLaravel\Server\ServableResourceWarmer;
use haddowg\JsonApiLaravel\Tests\Fixtures\MatchFilters\RelationLeafServiceProvider;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;

/**
 * A `WhereColumn` reaching through a path to a relation rather than a stored column is
 * refused by core's path resolution wherever it is declared, alone, in a toggle or in a
 * group: at route registration, by `jsonapi:optimize`, and by a request on either provider.
 *
 * @internal
 */
#[CoversNothing]
final class WhereColumnRelationLeafTest extends Orchestra
{
    private static string $store = 'eloquent';

    private const string REFUSAL = 'reaches through "album" to "lead" on type "mfAlbums", which is a relation; reach through it with the path and compare its id with WhereIdIn instead.';

    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $app['config'];
        $config->set('match_filters.store', self::$store);

        return [JsonApiServiceProvider::class, RelationLeafServiceProvider::class];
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
        Schema::create('mf_tracks', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title');
            $table->unsignedInteger('album_id')->nullable();
            $table->unsignedInteger('previous_id')->nullable();
        });
    }

    #[Test]
    public function routeRegistrationRefusesIt(): void
    {
        $this->declare();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(self::REFUSAL);

        $this->resolve(RouteRegistrar::class)->registerServer($this->resolve(Router::class));
    }

    #[Test]
    public function theWarmerReportsIt(): void
    {
        $this->declare();

        $problems = $this->resolve(ServableResourceWarmer::class)->warm();

        self::assertCount(1, \array_filter($problems, static fn(string $problem): bool => \str_contains($problem, '"followsLead" ' . self::REFUSAL)));
    }

    #[Test]
    public function aRequestIsRefusedOnEitherProvider(): void
    {
        foreach (['eloquent', 'memory'] as $store) {
            self::$store = $store;
            $this->refreshApplication();
            $this->defineDatabaseMigrations();
            $this->declare();

            foreach (['filter[followsLead]', 'filter[leadNext]=false', 'filter[either]=true'] as $query) {
                $response = $this->get('/api/mfLeafTracks?' . $query, ['Accept' => 'application/vnd.api+json']);
                self::assertSame(500, $response->getStatusCode(), $store . ' ' . $query . ': ' . $response->getContent());

                $this->withoutExceptionHandling();
                try {
                    $this->get('/api/mfLeafTracks?' . $query, ['Accept' => 'application/vnd.api+json']);
                    self::fail($store . ' ' . $query . ' ran');
                } catch (\LogicException $refusal) {
                    self::assertStringContainsString(self::REFUSAL, $refusal->getMessage(), $store . ' ' . $query);
                }
                $this->withExceptionHandling();
            }
        }
    }

    /**
     * Declares the filters after the routes registered without them.
     */
    private function declare(): void
    {
        $this->app?->make('config')->set('match_filters.relation_leaf', true);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function resolve(string $class): object
    {
        $resolved = $this->app?->make($class);
        self::assertInstanceOf($class, $resolved);

        return $resolved;
    }
}
