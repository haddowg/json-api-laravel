<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature\ComputedRelations;

use haddowg\JsonApiLaravel\DataProvider\RelatedIncludeBatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;

/**
 * On Eloquent, a computed relation whose closure reads an Eloquent relation as a property loads
 * that relation once for the page, not once per parent.
 *
 * @internal
 */
#[CoversNothing]
final class EloquentComputedRelationsTest extends ComputedRelationsTestCase
{
    /**
     * @var list<string>
     */
    private array $queries = [];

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

        DB::listen(function (QueryExecuted $query): void {
            $this->queries[] = $query->sql;
        });
    }

    protected function tearDown(): void
    {
        Model::preventLazyLoading(false);

        parent::tearDown();
    }

    #[Test]
    public function aComputedToOneWithIdentifierMetaLoadsItsRelationOnceForThePage(): void
    {
        $this->fetch('/api/imports?fields[imports]=creator')->assertOk();

        self::assertSame(1, $this->queriesOn('cr_accounts'));
    }

    #[Test]
    public function aLinkageOnlyComputedRelationLoadsItsRelationOnceForThePage(): void
    {
        $this->fetch('/api/accounts')->assertOk();

        self::assertSame(1, $this->queriesOn('cr_teams'));
    }

    #[Test]
    public function aComputedToManyLoadsItsMembersOnceForThePage(): void
    {
        $this->fetch('/api/imports?include=entries&fields[imports]=entries')->assertOk();

        self::assertSame(1, $this->queriesOn('cr_entries'));
    }

    #[Test]
    public function nestedComputedIncludesLoadEachRelationOnce(): void
    {
        $this->fetch('/api/imports?include=creator.squad&fields[imports]=creator')->assertOk();

        self::assertSame(1, $this->queriesOn('cr_accounts'));
        self::assertSame(1, $this->queriesOn('cr_teams'));
    }

    #[Test]
    public function aComputedRelationToAScopedTypeLoadsOnce(): void
    {
        $this->fetch('/api/imports?fields[imports]=auditor')->assertOk();

        self::assertSame(1, $this->queriesOn('cr_accounts'));
    }

    #[Test]
    public function preventLazyLoadingDoesNotThrowForTheBatchedRead(): void
    {
        Model::preventLazyLoading();

        $response = $this->fetch('/api/imports?include=creator.squad,entries');

        $response->assertOk();
        self::assertSame(['1', '2'], $this->includedIds($response, 'teams'));
    }

    #[Test]
    public function preventLazyLoadingThrowsForTheSameReadUnbatched(): void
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
    protected function fetch(string $uri, ?string $profile = null): TestResponse
    {
        $this->queries = [];

        return parent::fetch($uri, $profile);
    }

    private function queriesOn(string $table): int
    {
        return \count(\array_filter($this->queries, static fn(string $sql): bool => \str_contains($sql, 'from "' . $table . '"')));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function aComputedToManyRendersItsLinkageWithoutAnInclude(): void
    {
        $imports = $this->fetch('/api/imports')->assertOk()->json('data');
        self::assertIsArray($imports);
        self::assertNotSame([], $imports);

        foreach ($imports as $import) {
            // The closure's result is the relation's value, so there is nothing to load later.
            self::assertIsArray(\data_get($import, 'relationships.entries.data'));
            self::assertIsArray(\data_get($import, 'relationships.entries.links'));
        }
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function aLazyComputedRelationRendersLinksOnlyAndNeverRunsItsClosure(): void
    {
        $imports = $this->fetch('/api/imports')->assertOk()->json('data');
        self::assertIsArray($imports);
        self::assertNotSame([], $imports);
        $imports[] = $this->fetch('/api/imports/1')->assertOk()->json('data');

        foreach ($imports as $import) {
            foreach (['recent', 'keeper'] as $relation) {
                $relationship = \data_get($import, 'relationships.' . $relation);
                self::assertIsArray($relationship);
                self::assertArrayNotHasKey('data', $relationship, $relation);
                self::assertArrayHasKey('links', $relationship, $relation);
            }
        }
        self::assertSame(0, self::calls('recent'));
        self::assertSame(0, self::calls('keeper'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function anIncludeOrARelatedReadRunsALazyComputedRelation(): void
    {
        $included = $this->fetch('/api/imports/1?include=recent,keeper')->assertOk();
        self::assertIsArray($included->json('data.relationships.recent.data'));
        self::assertNotSame([], $included->json('data.relationships.recent.data'));
        self::assertSame('accounts', $included->json('data.relationships.keeper.data.type'));
        self::assertSame(1, self::calls('recent'));
        self::assertSame(1, self::calls('keeper'));

        self::assertNotSame([], $this->fetch('/api/imports/1/recent')->assertOk()->json('data'));
    }

    #[\PHPUnit\Framework\Attributes\Test]
    public function aComputedRelationWithNoLinksAlwaysRendersItsData(): void
    {
        $unlinked = $this->fetch('/api/imports/1')->assertOk()->json('data.relationships.unlinked');

        self::assertIsArray($unlinked);
        self::assertArrayNotHasKey('links', $unlinked);
        self::assertIsArray($unlinked['data'] ?? null);
        self::assertNotSame([], $unlinked['data']);
        self::assertSame(1, self::calls('unlinked'));
    }
}
