<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature;

use haddowg\JsonApiLaravel\Event\BeforeUpdateEvent;
use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\Tests\Fixtures\Mutations\Author;
use haddowg\JsonApiLaravel\Tests\Fixtures\Mutations\EloquentMutationsServiceProvider;
use haddowg\JsonApiLaravel\Tests\Fixtures\Mutations\Post;
use haddowg\JsonApiLaravel\Tests\Fixtures\Mutations\Tag;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * {@see RelationshipMutationTestCase} against the **reference Eloquent provider/persister
 * pair** over real SQL (in-memory SQLite): the {@see EloquentMutationsServiceProvider} wires
 * the pair + morph map, and the mutation arms drive `associate`/`dissociate` (BelongsTo,
 * MorphTo), the inverse-FK move (HasMany), and `sync`/`syncWithoutDetaching`/`detach`
 * (BelongsToMany) inside a transaction — refereed against the witness by the identical
 * assertions.
 *
 * @internal
 */
#[CoversNothing]
final class EloquentRelationshipMutationTest extends RelationshipMutationTestCase
{
    private const string FULL_REPLACEMENT_PROHIBITED = '{"errors":[{"status":"403","code":"FULL_REPLACEMENT_PROHIBITED","title":"Full replacement is prohibited","detail":"Full replacement of relationship \'posts\' is prohibited!","source":{"pointer":"\/data\/relationships\/posts"}}],"jsonapi":{"version":"1.1"}}';

    private const string REMOVAL_PROHIBITED = '{"errors":[{"status":"403","code":"REMOVAL_PROHIBITED","title":"Removal is prohibited","detail":"Removal of relationship \'posts\' is prohibited!","source":{"pointer":"\/data\/relationships\/posts"}}],"jsonapi":{"version":"1.1"}}';

    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            JsonApiServiceProvider::class,
            EloquentMutationsServiceProvider::class,
        ];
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
        Schema::create('mut_authors', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
        });
        Schema::create('mut_tags', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('label');
        });
        Schema::create('mut_posts', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title');
            $table->unsignedInteger('author_id')->nullable();
            $table->unsignedInteger('sponsor_id')->nullable();
            $table->unsignedInteger('moderator_id')->nullable();
            $table->unsignedInteger('feature_id')->nullable();
            $table->string('feature_type')->nullable();
        });
        Schema::create('mut_post_tag', static function (Blueprint $table): void {
            $table->unsignedInteger('post_id');
            $table->unsignedInteger('tag_id');
        });
        Schema::create('mut_pinned_tag', static function (Blueprint $table): void {
            $table->unsignedInteger('post_id');
            $table->unsignedInteger('tag_id');
        });
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedGraph();
    }

    public function test_removing_a_member_with_a_required_foreign_key_is_forbidden(): void
    {
        Schema::drop('mut_posts');
        Schema::create('mut_posts', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title');
            $table->unsignedInteger('author_id');
            $table->unsignedInteger('sponsor_id')->nullable();
            $table->unsignedInteger('moderator_id')->nullable();
            $table->unsignedInteger('feature_id')->nullable();
            $table->string('feature_type')->nullable();
        });
        Post::query()->create(['id' => 1, 'title' => 'Hello', 'author_id' => 1]);
        Post::query()->create(['id' => 2, 'title' => 'World', 'author_id' => 2]);

        $response = $this->writeManyRel('DELETE', '/api/authors/1/relationships/posts', [['type' => 'posts', 'id' => '1']]);
        $response->assertStatus(403);
        self::assertSame('REMOVAL_PROHIBITED', $response->json('errors.0.code'));

        $replace = $this->writeManyRel('PATCH', '/api/authors/1/relationships/posts', [['type' => 'posts', 'id' => '2']]);
        $replace->assertStatus(403);
        self::assertSame('FULL_REPLACEMENT_PROHIBITED', $replace->json('errors.0.code'));

        self::assertSame(['1'], $this->linkageIds($this->readRel('/api/authors/1/relationships/posts')));
        self::assertSame(['2'], $this->linkageIds($this->readRel('/api/authors/2/relationships/posts')));
    }

    public function test_an_orphan_refusal_answers_with_the_same_document_after_the_before_hooks(): void
    {
        Schema::drop('mut_posts');
        Schema::create('mut_posts', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title');
            $table->unsignedInteger('author_id');
            $table->unsignedInteger('sponsor_id')->nullable();
            $table->unsignedInteger('moderator_id')->nullable();
            $table->unsignedInteger('feature_id')->nullable();
            $table->string('feature_type')->nullable();
        });
        Post::query()->create(['id' => 1, 'title' => 'Hello', 'author_id' => 1]);
        Post::query()->create(['id' => 2, 'title' => 'World', 'author_id' => 2]);
        $updates = 0;
        Event::listen(BeforeUpdateEvent::class, static function () use (&$updates): void {
            ++$updates;
        });

        $replace = $this->writeManyRel('PATCH', '/api/authors/1/relationships/posts', [['type' => 'posts', 'id' => '2']]);
        $remove = $this->writeManyRel('DELETE', '/api/authors/1/relationships/posts', [['type' => 'posts', 'id' => '1']]);
        $body = $this->writeJsonApi('PATCH', '/api/authors/1', ['data' => ['type' => 'authors', 'id' => '1', 'relationships' => ['posts' => ['data' => [['type' => 'posts', 'id' => '2']]]]]]);

        // A relationship endpoint's body is the linkage, so the refusal points at `/data` there.
        $atEndpoint = static fn(string $document): string => \str_replace('\/data\/relationships\/posts', '\/data', $document);
        self::assertSame($atEndpoint(self::FULL_REPLACEMENT_PROHIBITED), $replace->getContent());
        self::assertSame($atEndpoint(self::REMOVAL_PROHIBITED), $remove->getContent());
        self::assertSame(self::FULL_REPLACEMENT_PROHIBITED, $body->getContent());
        // The update's refusal comes from storing the write, after its before hooks.
        self::assertSame(1, $updates);
        self::assertSame(['1'], $this->linkageIds($this->readRel('/api/authors/1/relationships/posts')));
        self::assertSame(['2'], $this->linkageIds($this->readRel('/api/authors/2/relationships/posts')));
    }

    protected function storedTagsOfPostOne(): array
    {
        return \array_values(\array_map(\strval(...), \array_filter(DB::table('mut_post_tag')->where('post_id', 1)->orderBy('tag_id')->pluck('tag_id')->all(), \is_scalar(...))));
    }

    protected function storedPostsOfAuthorTwo(): array
    {
        return \array_values(\array_map(\strval(...), \array_filter(DB::table('mut_posts')->where('author_id', 2)->orderBy('id')->pluck('id')->all(), \is_scalar(...))));
    }

    protected function assertStoredAsBefore(array $expected, mixed $actual): void
    {
        self::assertSame($expected, $actual);
    }

    /**
     * Seeds the SAME graph the in-memory witness carries: two authors, three tags, three
     * posts wiring the owner-side to-ones, the polymorphic `feature`, and the join to-many.
     */
    private function seedGraph(): void
    {
        $ada = Author::query()->create(['id' => 1, 'name' => 'Ada']);
        Author::query()->create(['id' => 2, 'name' => 'Grace']);

        $php = Tag::query()->create(['id' => 1, 'label' => 'php']);
        $json = Tag::query()->create(['id' => 2, 'label' => 'json']);
        Tag::query()->create(['id' => 3, 'label' => 'rust']);

        // Post 1 Hello: author Ada, feature the json Tag, tags [php, json].
        $hello = Post::query()->create([
            'id' => 1,
            'title' => 'Hello',
            'author_id' => 1,
            'feature_id' => $json->getKey(),
            'feature_type' => $json->getMorphClass(),
        ]);
        $hello->tags()->attach([1, 2]);

        // Post 2 World: author Grace, feature the Ada Author, tags [php].
        $world = Post::query()->create([
            'id' => 2,
            'title' => 'World',
            'author_id' => 2,
            'feature_id' => $ada->getKey(),
            'feature_type' => $ada->getMorphClass(),
        ]);
        $world->tags()->attach([1]);

        // Post 3 Empty: no relations.
        Post::query()->create(['id' => 3, 'title' => 'Empty']);
    }

    public function test_a_write_renders_the_to_many_it_set_and_a_later_read_renders_links_only(): void
    {
        $response = $this->writeJsonApi('PATCH', '/api/posts/1', ['data' => ['type' => 'posts', 'id' => '1', 'relationships' => ['tags' => ['data' => [['type' => 'tags', 'id' => '3']]]]]])->assertOk();
        self::assertSame([['type' => 'tags', 'id' => '3']], $response->json('data.relationships.tags.data'));

        $read = $this->readRel('/api/posts/1')->assertOk()->json('data.relationships.tags');
        self::assertIsArray($read);
        self::assertArrayHasKey('links', $read);
        self::assertArrayNotHasKey('data', $read);

        self::assertSame([['type' => 'tags', 'id' => '3']], $this->readRel('/api/posts/1?include=tags')->assertOk()->json('data.relationships.tags.data'));
    }
}
