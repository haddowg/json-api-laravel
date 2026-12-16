<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use Workbench\App\Models\MrBook;
use Workbench\App\Models\MrShelf;
use Workbench\App\Providers\MemberMoveRuleEloquentServiceProvider;

/**
 * {@see MemberMoveRuleConformanceTestCase} on Eloquent over SQLite, plus `stock`, a `hasMany`
 * the persister writes and reports owners for. Shelf 1 stocks book 1.
 *
 * @internal
 */
#[CoversNothing]
final class EloquentMemberMoveRuleConformanceTest extends MemberMoveRuleConformanceTestCase
{
    protected function conformanceServiceProvider(): string
    {
        return MemberMoveRuleEloquentServiceProvider::class;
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
        MrShelf::query()->create(['id' => 1, 'name' => 'Red']);
        MrShelf::query()->create(['id' => 2, 'name' => 'Blue']);
        MrBook::query()->create(['id' => 1, 'title' => 'One', 'shelf_id' => 1, 'borrower_id' => 1, 'featured_on_id' => 1, 'stock_shelf_id' => 1]);
        MrBook::query()->create(['id' => 2, 'title' => 'Two', 'shelf_id' => 1]);
        MrBook::query()->create(['id' => 3, 'title' => 'Three']);
        MrBook::query()->create(['id' => 4, 'title' => 'Four', 'shelf_id' => 2]);
    }

    protected function alsoOffering(): array
    {
        return ['PATCH /mr-shelves/{id}/relationships/pick', 'PATCH /mr-shelves/{id}/relationships/stock', 'POST /mr-shelves/{id}/relationships/stock'];
    }

    #[Test]
    public function aRelationThePersisterWritesIsRefusedThroughItsBelongsTo(): void
    {
        $endpoint = $this->send('POST', '/api/mr-shelves/2/relationships/stock', ['data' => [$this->book('2'), $this->book('1')]]);
        $endpoint->assertForbidden();
        self::assertSame([[self::CODE, '/data/0'], [self::CODE, '/data/1']], $this->errors($endpoint));

        $update = $this->send('PATCH', '/api/mr-shelves/2', ['data' => ['type' => 'mr-shelves', 'id' => '2', 'relationships' => ['stock' => ['data' => [$this->book('1')]]]]]);
        $update->assertForbidden();
        self::assertSame([[self::CODE, '/data/relationships/stock/data/0']], $this->errors($update));

        $create = $this->send('POST', '/api/mr-shelves', ['data' => ['type' => 'mr-shelves', 'attributes' => ['name' => 'Green'], 'relationships' => ['stock' => ['data' => [$this->book('1')]]]]]);
        $create->assertForbidden();
        self::assertSame([[self::CODE, '/data/relationships/stock/data/0']], $this->errors($create));

        self::assertSame(['1'], $this->members('1', 'stock'));
    }

    #[Test]
    public function aHasOneThePersisterWritesIsRefusedAtItsLinkage(): void
    {
        $endpoint = $this->send('PATCH', '/api/mr-shelves/2/relationships/pick', ['data' => $this->book('1')]);
        $endpoint->assertForbidden();
        self::assertSame([[self::CODE, '/data']], $this->errors($endpoint));

        $update = $this->send('PATCH', '/api/mr-shelves/2', ['data' => ['type' => 'mr-shelves', 'id' => '2', 'relationships' => ['pick' => ['data' => $this->book('3')]]]]);
        $update->assertForbidden();
        self::assertSame([[self::CODE, '/data/relationships/pick/data']], $this->errors($update));

        self::assertNull(MrBook::query()->findOrFail(3)->pick_of_id);
    }
}
