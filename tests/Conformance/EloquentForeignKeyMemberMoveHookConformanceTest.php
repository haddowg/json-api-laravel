<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use haddowg\JsonApiLaravel\Tests\Fixtures\MemberMove\MemberMoveEloquentServiceProvider;
use PHPUnit\Framework\Attributes\CoversNothing;
use Workbench\App\ForeignKey\ForeignKeySeed;
use Workbench\App\Providers\ForeignKeyEloquentServiceProvider;

/**
 * {@see ForeignKeyMemberMoveHookConformanceTestCase} on Eloquent over SQLite.
 *
 * @internal
 */
#[CoversNothing]
final class EloquentForeignKeyMemberMoveHookConformanceTest extends ForeignKeyMemberMoveHookConformanceTestCase
{
    protected function conformanceServiceProviders(): array
    {
        return [ForeignKeyEloquentServiceProvider::class, MemberMoveEloquentServiceProvider::class];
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
        $this->loadMigrationsFrom(\dirname(__DIR__, 2) . '/workbench/database/migrations');
    }

    protected function seedConformanceData(): void
    {
        ForeignKeySeed::seedEloquent();
    }
}
