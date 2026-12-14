<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\Tests\Fixtures\EloquentRelations\Author;
use haddowg\JsonApiLaravel\Tests\Fixtures\EloquentRelations\EloquentBlogRelationsServiceProvider;
use haddowg\JsonApiLaravel\Tests\Fixtures\EloquentRelations\Post;
use haddowg\JsonApiLaravel\Tests\Fixtures\EloquentRelations\Tag;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;

#[CoversNothing]
final class EloquentPolymorphicNestedIncludeConformanceTest extends PolymorphicNestedIncludeConformanceTestCase
{
    #[Test]
    public function theNestedIncludeLoadsOnlyTheDeclaringTypesTargets(): void
    {
        $baseline = $this->queries('/api/posts/1?include=related');
        $nested = $this->queries('/api/posts/1?include=related.owner');

        // A tag's owner is an eager to-one, already batch-loaded for its linkage, so including
        // it reads nothing more, and the author member, which has no owner, reads nothing.
        self::assertSame($baseline, $nested);
    }

    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [JsonApiServiceProvider::class, EloquentBlogRelationsServiceProvider::class];
    }

    /**
     * @param \Illuminate\Foundation\Application $app
     */
    protected function defineEnvironment($app): void
    {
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
        Schema::create('blog_authors', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
        });
        Schema::create('blog_tags', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('label');
            $table->unsignedInteger('owner_id')->nullable();
        });
        Schema::create('blog_posts', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title');
            $table->unsignedInteger('author_id')->nullable();
            $table->unsignedInteger('feature_id')->nullable();
            $table->string('feature_type')->nullable();
            $table->unsignedInteger('pin_id')->nullable();
            $table->string('pin_type')->nullable();
        });
        Schema::create('blog_post_tag', static function (Blueprint $table): void {
            $table->unsignedInteger('post_id');
            $table->unsignedInteger('tag_id');
            $table->integer('position')->default(0);
        });
        Schema::create('blog_post_members', static function (Blueprint $table): void {
            $table->unsignedInteger('post_id');
            $table->unsignedInteger('member_id');
            $table->string('member_type');
        });
    }

    protected function setUp(): void
    {
        parent::setUp();

        // The graph the in-memory witness builds in BlogRelationsServiceProvider.
        $ada = Author::query()->create(['id' => 1, 'name' => 'Ada']);
        Author::query()->create(['id' => 2, 'name' => 'Grace']);
        $php = Tag::query()->create(['id' => 1, 'label' => 'php', 'owner_id' => $ada->id]);
        $json = Tag::query()->create(['id' => 2, 'label' => 'json']);

        $hello = Post::query()->create(['id' => 1, 'title' => 'Hello', 'author_id' => 1, 'feature_id' => $json->id, 'feature_type' => $json->getMorphClass(), 'pin_id' => $php->id, 'pin_type' => $php->getMorphClass()]);
        $hello->tags()->attach([1 => ['position' => 0], 2 => ['position' => 1]]);
        $hello->relatedAuthors()->attach($ada->id);
        $hello->relatedTags()->attach($php->id);

        $world = Post::query()->create(['id' => 2, 'title' => 'World', 'author_id' => 2, 'feature_id' => $ada->id, 'feature_type' => $ada->getMorphClass()]);
        $world->tags()->attach([1 => ['position' => 0]]);
        $world->relatedTags()->attach($json->id);

        Post::query()->create(['id' => 3, 'title' => 'Empty', 'author_id' => null]);
    }

    private function queries(string $uri): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->fetch($uri)->assertOk();
        $count = \count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
