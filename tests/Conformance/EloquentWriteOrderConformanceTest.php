<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use haddowg\JsonApiLaravel\DataPersister\Eloquent\EloquentDataPersister;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use Workbench\App\Models\Queue;
use Workbench\App\Models\Song;
use Workbench\App\Positioned\Fixtures;
use Workbench\App\Providers\PositionedEloquentServiceProvider;

/**
 * {@see WriteOrderConformanceTestCase} against the reference Eloquent provider over in-memory
 * SQLite: at the check, the database still holds the rows as they were.
 *
 * @internal
 */
#[CoversNothing]
class EloquentWriteOrderConformanceTest extends WriteOrderConformanceTestCase
{
    protected function conformanceServiceProvider(): string
    {
        return PositionedEloquentServiceProvider::class;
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
        foreach (Fixtures::queues() as $id => $row) {
            Queue::query()->create(['id' => $id, 'name' => $row['name']]);
        }
        foreach (Fixtures::songs() as $id => $row) {
            Song::query()->create(['id' => $id, 'title' => $row['title'], 'queue_id' => $row['queue'], 'slot' => $row['slot']]);
        }
        foreach (Fixtures::queues() as $id => $row) {
            $queue = Queue::query()->findOrFail($id);
            foreach ($row['favourites'] as $position => $songId) {
                $queue->favourites()->attach($songId, ['position' => $position]);
            }
            foreach ($row['mix'] as $position => $songId) {
                $queue->mixRows()->create(['item_type' => 'songs', 'song_id' => $songId, 'position' => $position]);
                $queue->looseMixRows()->create(['song_id' => $songId, 'position' => $position]);
            }
        }
    }

    #[Test]
    public function aTransactionRefusesToCommitWritesItNeverRan(): void
    {
        $persister = new EloquentDataPersister(['queues' => Queue::class]);
        $persister->beginTransaction();
        try {
            $persister->defer(static function (): void {});
            $this->expectException(\LogicException::class);
            $persister->commit();
        } finally {
            $persister->rollback();
        }
    }

    protected function stored(): array
    {
        $songs = [];
        foreach (DB::table('pq_songs')->where('queue_id', 1)->orderBy('slot')->get(['id', 'slot']) as $row) {
            \assert(\is_object($row));
            $id = $row->id ?? null;
            $slot = $row->slot ?? null;
            self::assertTrue(\is_scalar($id));
            $songs[(string) $id] = \is_numeric($slot) ? (int) $slot : null;
        }

        return [
            'mix' => self::rows('pq_mix_rows'),
            'looseMix' => self::rows('pq_loose_mix_rows'),
            'songs' => $songs,
        ];
    }

    protected function assertStoredAsBefore(array $expected, mixed $actual): void
    {
        self::assertIsArray($actual);
        self::assertSame($expected, \array_intersect_key($actual, $expected));
    }

    /**
     * @return array<array-key, int|null>
     */
    private static function rows(string $table): array
    {
        $positions = [];
        foreach (DB::table($table)->where('queue_id', 1)->orderBy('position')->get(['song_id', 'position']) as $row) {
            \assert(\is_object($row));
            $song = $row->song_id ?? null;
            $position = $row->position ?? null;
            self::assertTrue(\is_scalar($song));
            $positions[(string) $song] = \is_numeric($position) ? (int) $position : null;
        }

        return $positions;
    }
}
