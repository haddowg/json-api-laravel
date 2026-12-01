<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature\RenderedLinkage;

use haddowg\JsonApiLaravel\Tests\Fixtures\RenderedLinkage\RenderedLinkageServiceProvider;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * @internal
 */
final class EloquentRenderedLinkageTest extends RenderedLinkageTestCase
{
    protected function store(): string
    {
        return 'eloquent';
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
        Schema::create('rl_shelves', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
        });
        Schema::create('rl_books', static function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('shelf_id');
            $table->string('title');
        });
        foreach (RenderedLinkageServiceProvider::SHELVES as $id => $name) {
            DB::table('rl_shelves')->insert(['id' => $id, 'name' => $name]);
        }
        foreach (RenderedLinkageServiceProvider::BOOKS as [$id, $title, $shelf]) {
            DB::table('rl_books')->insert(['id' => $id, 'title' => $title, 'shelf_id' => $shelf]);
        }
    }
}
