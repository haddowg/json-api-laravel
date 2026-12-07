<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Support;

use haddowg\JsonApiLaravel\Federation\ApplicationRequestHandler;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Workbench\App\MusicCatalog\Federation\CatalogOwner;

/**
 * Serves the admin server's remote `favorites` from a second application instance of the
 * test, built as the test builds its own, as the default server that owns them. The owner
 * shares the test's database connection, so it reads what the test seeded.
 *
 * @mixin \Orchestra\Testbench\TestCase
 */
trait ServesCatalogOwner
{
    private ?Application $catalogOwner = null;

    private bool $buildingCatalogOwner = false;

    /**
     * Binds {@see CatalogOwner} on `$app` to the owner application. Call it from
     * `defineEnvironment()`.
     */
    protected function bindCatalogOwner(Application $app): void
    {
        if ($this->buildingCatalogOwner) {
            return;
        }

        $app->singleton(CatalogOwner::class, fn(): CatalogOwner => new CatalogOwner(
            new ApplicationRequestHandler(fn(): Application => $this->catalogOwnerApplication($app), '/api'),
        ));
    }

    /**
     * Whether a read has asked the owner anything yet.
     */
    protected function catalogOwnerBooted(): bool
    {
        return $this->catalogOwner !== null;
    }

    protected function tearDownServesCatalogOwner(): void
    {
        $this->catalogOwner?->flush();
        $this->catalogOwner = null;
    }

    private function catalogOwnerApplication(Application $caller): Application
    {
        $this->buildingCatalogOwner = true;
        try {
            $owner = $this->createApplication();
        } finally {
            $this->buildingCatalogOwner = false;
        }

        $connection = $caller->make('db')->connection();
        $ownerConnection = $owner->make('db')->connection();
        if ($connection instanceof Connection && $ownerConnection instanceof Connection) {
            $ownerConnection->setPdo($connection->getPdo());
            $ownerConnection->setReadPdo($connection->getReadPdo());
        }

        return $this->catalogOwner = $owner;
    }
}
