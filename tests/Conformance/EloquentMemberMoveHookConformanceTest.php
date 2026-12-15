<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use PHPUnit\Framework\Attributes\CoversNothing;
use Workbench\App\Models\GateWidget;
use Workbench\App\Providers\GateOrderEloquentServiceProvider;

/**
 * {@see MemberMoveHookConformanceTestCase} on Eloquent over SQLite.
 *
 * @internal
 */
#[CoversNothing]
final class EloquentMemberMoveHookConformanceTest extends MemberMoveHookConformanceTestCase
{
    protected function conformanceServiceProvider(): string
    {
        return GateOrderEloquentServiceProvider::class;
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
        GateWidget::query()->create(['id' => 1, 'name' => 'mine', 'owner' => 'user', 'partner_id' => 2]);
        GateWidget::query()->create(['id' => 2, 'name' => 'theirs', 'owner' => 'other']);
        GateWidget::query()->create(['id' => 3, 'name' => 'secret', 'owner' => 'user']);
        GateWidget::query()->create(['id' => 4, 'name' => 'child', 'owner' => 'other', 'parent_id' => 2]);
    }
}
