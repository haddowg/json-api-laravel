<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApiLaravel\DataPersister\DataPersisterRegistry;
use haddowg\JsonApiLaravel\DataPersister\Eloquent\EloquentDataPersister;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use Workbench\App\LinkRows\Fixtures;
use Workbench\App\Models\Board;
use Workbench\App\Models\BoardItem;
use Workbench\App\Models\Note;
use Workbench\App\Models\Photo;
use Workbench\App\Providers\LinkRowsEloquentServiceProvider;

/**
 * {@see HookedLinkRowsConformanceTestCase} against the reference Eloquent provider.
 *
 * @internal
 */
#[CoversNothing]
final class EloquentHookedLinkRowsConformanceTest extends HookedLinkRowsConformanceTestCase
{
    protected function conformanceServiceProvider(): string
    {
        return LinkRowsEloquentServiceProvider::class;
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
        foreach (Fixtures::notes() as $id => $title) {
            Note::query()->create(['id' => $id, 'title' => $title]);
        }
        foreach (Fixtures::photos() as $id => $caption) {
            Photo::query()->create(['id' => $id, 'caption' => $caption]);
        }
        foreach (Fixtures::boards() as $id => $row) {
            $board = Board::query()->create(['id' => $id, 'name' => $row['name']]);
            foreach ($row['items'] as $item) {
                $board->boardItems()->create(['item_type' => $item['type'], 'item_id' => $item['id'], 'position' => $item['position'], 'label' => $item['label']]);
            }
        }
    }

    protected function storeItem(string $board, string $type, int $id): void
    {
        BoardItem::query()->create(['board_id' => (int) $board, 'item_type' => $type, 'item_id' => $id, 'position' => 0]);
    }

    #[Test]
    public function onlyARelationWrittenThroughItsForeignKeyCanRefuseToDetach(): void
    {
        $persister = $this->app?->make(DataPersisterRegistry::class)->forType('boards');
        self::assertInstanceOf(EloquentDataPersister::class, $persister);
        $hook = static fn(mixed $board): mixed => $board;

        // A board item's board_id is NOT NULL.
        self::assertTrue($persister->canRefuseDetachment('boards', HasMany::make('boardItems', 'notes')->build()));
        // A fill hook, or an identified MorphToMany's link rows, never reach that check.
        self::assertFalse($persister->canRefuseDetachment('boards', HasMany::make('boardItems', 'notes')->fillUsing($hook)->build()));
        self::assertFalse($persister->canRefuseDetachment('boards', MorphToMany::make('items', ['notes', 'photos'])->storedAs('boardItems')->through(BoardItem::class)->identifiedByRows(owner: 'board', type: 'item_type', id: 'item_id')->build()));
        self::assertFalse($persister->canRefuseDetachment('boards', MorphToMany::make('items', ['notes', 'photos'])->storedAs('boardItems')->through(BoardItem::class)->identifiedByRows(owner: 'board', type: 'item_type', id: 'item_id')->fillUsing($hook)->build()));
    }
}
