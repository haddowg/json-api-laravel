<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use Workbench\App\Models\BcEntry;
use Workbench\App\Models\BcLedger;
use Workbench\App\Providers\BcEloquentServiceProvider;

/**
 * {@see BeforeCommitConformanceTestCase} on Eloquent over SQLite, where each read of a ledger
 * is a new model instance, plus that a failed check leaves no transaction open.
 *
 * @internal
 */
#[CoversNothing]
final class EloquentBeforeCommitConformanceTest extends BeforeCommitConformanceTestCase
{
    protected function conformanceServiceProvider(): string
    {
        return BcEloquentServiceProvider::class;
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
        $first = BcLedger::query()->create(['name' => 'first']);
        $second = BcLedger::query()->create(['name' => 'second']);
        BcLedger::query()->create(['name' => 'invalid']);
        BcEntry::query()->create(['kind' => 'default', 'bc_ledger_id' => $first->id]);
        BcEntry::query()->create(['kind' => 'normal', 'bc_ledger_id' => $first->id]);
        BcEntry::query()->create(['kind' => 'default', 'bc_ledger_id' => $second->id]);
    }

    #[Test]
    public function aFailedCheckLeavesNoTransactionOpen(): void
    {
        $this->jsonApi()->delete('/api/bcEntries/1')->assertStatus(422);
        $this->atomic([['op' => 'remove', 'ref' => ['type' => 'bcEntries', 'id' => '1']]])->assertStatus(422);

        self::assertSame(0, DB::connection()->transactionLevel());
    }
}
