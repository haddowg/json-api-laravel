<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature\ComputedRelations;

use haddowg\JsonApiLaravel\DataProvider\RelatedIncludeBatcher;
use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\Tests\Fixtures\ComputedRelations\ComputedRelationsServiceProvider;
use haddowg\JsonApiLaravel\Tests\Fixtures\ComputedRelations\ImportResource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * A relation computed by an `extractUsing()` closure that reads an Eloquent relation as a
 * property loads that relation once for the page, not once per parent, and its closure runs
 * once per parent.
 *
 * Seed: imports 1 "Jan" (creator 1, auditor 3, entries a and b), 2 "Feb" (creator 2, auditor 4,
 * entry c), 3 "Mar" (creator 3, auditor 1, no entries) and 4 "Apr" (no creator or auditor, entry
 * d). Accounts 1 Ada and 3 Cleo are on team 1 Core, 2 Brian on team 2 Edge, and 4 Dan on none.
 * The `auditors` provider hides account 4.
 *
 * @internal
 */
#[CoversNothing]
final class EloquentComputedRelationsTest extends Orchestra
{
    /**
     * @var list<string>
     */
    private array $queries = [];

    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [JsonApiServiceProvider::class, ComputedRelationsServiceProvider::class];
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
        Schema::create('cr_teams', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
        });
        Schema::create('cr_accounts', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
            $table->unsignedInteger('team_id')->nullable();
        });
        Schema::create('cr_imports', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title');
            $table->unsignedInteger('created_by_id')->nullable();
            $table->unsignedInteger('auditor_id')->nullable();
        });
        Schema::create('cr_entries', static function (Blueprint $table): void {
            $table->increments('id');
            $table->unsignedInteger('import_id');
            $table->string('label');
        });
    }

    protected function setUp(): void
    {
        parent::setUp();

        DB::table('cr_teams')->insert([['id' => 1, 'name' => 'Core'], ['id' => 2, 'name' => 'Edge']]);
        DB::table('cr_accounts')->insert([
            ['id' => 1, 'name' => 'Ada', 'team_id' => 1],
            ['id' => 2, 'name' => 'Brian', 'team_id' => 2],
            ['id' => 3, 'name' => 'Cleo', 'team_id' => 1],
            ['id' => 4, 'name' => 'Dan', 'team_id' => null],
        ]);
        DB::table('cr_imports')->insert([
            ['id' => 1, 'title' => 'Jan', 'created_by_id' => 1, 'auditor_id' => 3],
            ['id' => 2, 'title' => 'Feb', 'created_by_id' => 2, 'auditor_id' => 4],
            ['id' => 3, 'title' => 'Mar', 'created_by_id' => 3, 'auditor_id' => 1],
            ['id' => 4, 'title' => 'Apr', 'created_by_id' => null, 'auditor_id' => null],
        ]);
        DB::table('cr_entries')->insert([
            ['id' => 1, 'import_id' => 1, 'label' => 'a'],
            ['id' => 2, 'import_id' => 1, 'label' => 'b'],
            ['id' => 3, 'import_id' => 2, 'label' => 'c'],
            ['id' => 4, 'import_id' => 4, 'label' => 'd'],
        ]);

        ImportResource::$creatorCalls = 0;
        DB::listen(function (\Illuminate\Database\Events\QueryExecuted $query): void {
            $this->queries[] = $query->sql;
        });
    }

    protected function tearDown(): void
    {
        Model::preventLazyLoading(false);

        parent::tearDown();
    }

    public function test_a_computed_to_one_with_identifier_meta_loads_its_relation_once_for_the_page(): void
    {
        $response = $this->fetch('/api/imports?fields[imports]=creator');

        $response->assertOk();
        self::assertSame(['1', '2', '3', null], [
            $response->json('data.0.relationships.creator.data.id'),
            $response->json('data.1.relationships.creator.data.id'),
            $response->json('data.2.relationships.creator.data.id'),
            $response->json('data.3.relationships.creator.data.id'),
        ]);
        self::assertSame('Ada', $response->json('data.0.relationships.creator.data.meta.name'));
        self::assertSame('Brian', $response->json('data.1.relationships.creator.data.meta.name'));
        self::assertArrayHasKey('data', (array) $response->json('data.3.relationships.creator'));
        self::assertNull($response->json('data.3.relationships.creator.data'));
        self::assertSame(1, $this->queriesOn('cr_accounts'));
    }

    public function test_a_linkage_only_computed_relation_loads_its_relation_once_for_the_page(): void
    {
        $response = $this->fetch('/api/accounts');

        $response->assertOk();
        self::assertSame('1', $response->json('data.0.relationships.squad.data.id'));
        self::assertSame('2', $response->json('data.1.relationships.squad.data.id'));
        self::assertNull($response->json('data.3.relationships.squad.data'));
        self::assertSame(1, $this->queriesOn('cr_teams'));
    }

    public function test_a_computed_to_many_loads_its_members_once_for_the_page(): void
    {
        $response = $this->fetch('/api/imports?include=entries&fields[imports]=entries');

        $response->assertOk();
        self::assertSame(['1', '2'], \array_column((array) $response->json('data.0.relationships.entries.data'), 'id'));
        self::assertSame(['3'], \array_column((array) $response->json('data.1.relationships.entries.data'), 'id'));
        self::assertSame([], $response->json('data.2.relationships.entries.data'));
        self::assertSame(['4'], \array_column((array) $response->json('data.3.relationships.entries.data'), 'id'));
        self::assertSame(['1', '2', '3', '4'], $this->includedIds($response, 'entries'));
        self::assertSame(1, $this->queriesOn('cr_entries'));
    }

    public function test_nested_computed_includes_load_each_relation_once(): void
    {
        $response = $this->fetch('/api/imports?include=creator.squad&fields[imports]=creator');

        $response->assertOk();
        self::assertSame(['1', '2', '3'], $this->includedIds($response, 'accounts'));
        self::assertSame(['1', '2'], $this->includedIds($response, 'teams'));
        self::assertSame(1, $this->queriesOn('cr_accounts'));
        self::assertSame(1, $this->queriesOn('cr_teams'));
    }

    public function test_a_computed_relation_to_a_scoped_type_is_still_narrowed(): void
    {
        $linkage = $this->fetch('/api/imports?fields[imports]=auditor');

        $linkage->assertOk();
        self::assertSame('3', $linkage->json('data.0.relationships.auditor.data.id'));
        self::assertNull($linkage->json('data.1.relationships.auditor.data'));
        self::assertSame('1', $linkage->json('data.2.relationships.auditor.data.id'));
        self::assertSame(1, $this->queriesOn('cr_accounts'));

        $included = $this->fetch('/api/imports?include=auditor&fields[imports]=auditor');

        $included->assertOk();
        self::assertNull($included->json('data.1.relationships.auditor.data'));
        self::assertSame(['1', '3'], $this->includedIds($included, 'auditors'));
    }

    public function test_the_closure_runs_once_per_parent(): void
    {
        $this->fetch('/api/imports?fields[imports]=creator')->assertOk();
        self::assertSame(4, ImportResource::$creatorCalls);

        ImportResource::$creatorCalls = 0;
        $this->fetch('/api/imports?include=creator.squad&fields[imports]=creator')->assertOk();
        self::assertSame(4, ImportResource::$creatorCalls);
    }

    public function test_prevent_lazy_loading_does_not_throw_for_the_batched_read(): void
    {
        Model::preventLazyLoading();

        $response = $this->fetch('/api/imports?include=creator.squad,entries');

        $response->assertOk();
        self::assertSame(['1', '2'], $this->includedIds($response, 'teams'));
    }

    public function test_prevent_lazy_loading_throws_for_the_same_read_unbatched(): void
    {
        Model::preventLazyLoading();
        $batcher = $this->app?->make(RelatedIncludeBatcher::class);
        self::assertInstanceOf(RelatedIncludeBatcher::class, $batcher);
        $batcher->disable();

        try {
            $this->fetch('/api/imports?fields[imports]=creator')->assertStatus(500);
        } finally {
            $batcher->enable();
        }
    }

    /**
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function fetch(string $uri): TestResponse
    {
        $this->queries = [];

        return $this->get($uri, ['Accept' => 'application/vnd.api+json']);
    }

    private function queriesOn(string $table): int
    {
        return \count(\array_filter($this->queries, static fn(string $sql): bool => \str_contains($sql, 'from "' . $table . '"')));
    }

    /**
     * @param TestResponse<\Symfony\Component\HttpFoundation\Response> $response
     *
     * @return list<string>
     */
    private function includedIds(TestResponse $response, string $type): array
    {
        $ids = [];
        foreach ((array) $response->json('included') as $resource) {
            if (\is_array($resource) && ($resource['type'] ?? null) === $type && \is_string($resource['id'] ?? null)) {
                $ids[] = $resource['id'];
            }
        }
        \sort($ids);

        return $ids;
    }
}
