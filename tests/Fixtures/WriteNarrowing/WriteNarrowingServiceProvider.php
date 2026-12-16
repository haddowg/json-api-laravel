<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\WriteNarrowing;

use haddowg\JsonApi\Resource\Field\Accessor;
use haddowg\JsonApiLaravel\DataPersister\Eloquent\EloquentDataPersister;
use haddowg\JsonApiLaravel\DataPersister\InMemoryDataPersister;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider;
use haddowg\JsonApiLaravel\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;

/**
 * The write narrowing suite, on Eloquent or the in-memory witness by
 * `write_narrowing.store`. Task 1 stores a value outside every update narrowing; tasks 2
 * and 3 are its watchers.
 */
final class WriteNarrowingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        JsonApi::register([WnTaskResource::class]);

        if (config('write_narrowing.store') === 'memory') {
            $second = new WnTaskRecord('2');
            $third = new WnTaskRecord('3');
            $provider = new InMemoryDataProvider(
                'wn-tasks',
                [
                    '1' => new WnTaskRecord(
                        '1',
                        WnState::Completed,
                        'Nightly export',
                        priority: 9,
                        ceiling: 3,
                        note: '',
                        code: 'LEGACY-01',
                        reason: 'n/a',
                        slug: 'gamma',
                        tags: ['one', 'two', 'three'],
                        window: ['mode' => 'legacy', 'size' => 3],
                        step: ['kind' => 'wait', 'seconds' => 600],
                        contact: ['phone' => '555 0100'],
                        watchers: [$second, $third],
                    ),
                    '2' => $second,
                    '3' => $third,
                ],
                identify: static function (object $row): string {
                    $id = Accessor::get($row, 'id');

                    return \is_scalar($id) ? (string) $id : '';
                },
                assignId: static function (object $row, string $id): void {
                    Accessor::set($row, 'id', $id);
                },
            );
            JsonApi::provider($provider);
            JsonApi::persister(new InMemoryDataPersister(
                'wn-tasks',
                $provider->store(),
                static fn(): WnTaskRecord => new WnTaskRecord(),
                static fn(string $type, string $id): ?object => $provider->store()->find($id),
            ));

            return;
        }

        $models = ['wn-tasks' => WnTask::class];
        JsonApi::provider(new EloquentDataProvider($models), priority: -128);
        JsonApi::persister(new EloquentDataPersister($models), priority: -128);
    }

    public static function migrate(): void
    {
        Schema::create('wn_tasks', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('state')->default('queued');
            $table->string('label')->nullable();
            $table->integer('priority')->nullable();
            $table->integer('ceiling')->nullable();
            $table->string('note')->default('');
            $table->string('code')->nullable();
            $table->string('reason')->nullable();
            $table->string('slug')->nullable();
            $table->json('tags')->nullable();
            $table->json('window')->nullable();
            $table->json('step')->nullable();
            $table->json('contact')->nullable();
            $table->unsignedInteger('parent_id')->nullable();
        });
        Schema::create('wn_task_watcher', static function (Blueprint $table): void {
            $table->unsignedInteger('task_id');
            $table->unsignedInteger('watcher_id');
        });

        DB::table('wn_tasks')->insert([
            'id' => 1,
            'state' => 'completed',
            'label' => 'Nightly export',
            'priority' => 9,
            'ceiling' => 3,
            'note' => '',
            'code' => 'LEGACY-01',
            'reason' => 'n/a',
            'slug' => 'gamma',
            'tags' => '["one","two","three"]',
            'window' => '{"mode":"legacy","size":3}',
            'step' => '{"kind":"wait","seconds":600}',
            'contact' => '{"phone":"555 0100"}',
        ]);
        DB::table('wn_tasks')->insert([['id' => 2, 'tags' => '[]'], ['id' => 3, 'tags' => '[]']]);
        DB::table('wn_task_watcher')->insert([['task_id' => 1, 'watcher_id' => 2], ['task_id' => 1, 'watcher_id' => 3]]);
    }
}
