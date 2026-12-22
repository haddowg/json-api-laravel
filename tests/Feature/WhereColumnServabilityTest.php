<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature;

use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\Routing\RouteRegistrar;
use haddowg\JsonApiLaravel\Server\ServableResourceWarmer;
use haddowg\JsonApiLaravel\Tests\Fixtures\MatchFilters\BrokenMatchFiltersServiceProvider;
use haddowg\JsonApiLaravel\Tests\Support\InteractsWithOpenApiDocument;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\Test;

/**
 * A column comparison through a to-many fails route registration and `jsonapi:optimize`,
 * and one naming a column its model's table doesn't have fails `jsonapi:optimize`, at any
 * depth of a group.
 *
 * @internal
 */
final class WhereColumnServabilityTest extends Orchestra
{
    use InteractsWithOpenApiDocument;

    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [JsonApiServiceProvider::class, BrokenMatchFiltersServiceProvider::class];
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
        Schema::create('mf_albums', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title');
            $table->unsignedInteger('label_id')->nullable();
        });
    }

    #[Test]
    public function routeRegistrationRefusesAPathThroughAToMany(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('crosses a to-many relation');

        $this->resolve(RouteRegistrar::class)->registerServer($this->resolve(Router::class));
    }

    #[Test]
    public function theWarmerReportsThePathAndEveryUnknownColumn(): void
    {
        $problems = \implode("\n", $this->resolve(ServableResourceWarmer::class)->warm());

        self::assertStringContainsString('crosses a to-many relation', $problems);
        self::assertStringContainsString('The filter "typo" on type "mfBrokenAlbums" compares column "subtitle"', $problems);
        self::assertStringContainsString('The filter "headline" on type "mfBrokenAlbums" compares column "headline"', $problems);
        self::assertStringContainsString('The filter "typoThrough" on type "mfBrokenAlbums" compares column "caption"', $problems);
        // The column a path reaches is the reached model's, and the valid comparisons pass.
        self::assertStringNotContainsString('compares column "name"', $problems);
        self::assertStringNotContainsString('compares column "title"', $problems);
    }
}
