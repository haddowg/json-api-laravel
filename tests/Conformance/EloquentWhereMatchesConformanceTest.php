<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use haddowg\JsonApiLaravel\Tests\Fixtures\MatchFilters\MatchFiltersServiceProvider;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * {@see WhereMatchesConformanceTestCase} against the reference Eloquent provider over
 * in-memory SQLite, plus the SQL a toggle's `false` and a comparison through a path issue.
 *
 * @internal
 */
#[CoversNothing]
final class EloquentWhereMatchesConformanceTest extends WhereMatchesConformanceTestCase
{
    #[Test]
    #[Group('spec:fetching-filtering')]
    public function falseIsTheCaseFormSoAnUnknownConditionFallsUnderIt(): void
    {
        $select = $this->trackSelect('filter[remixed]=false');

        self::assertStringContainsString('where case when (("mf_tracks"."mix" <> "mf_tracks"."master")) then 1 else 0 end = 0', $select);
    }

    #[Test]
    #[Group('spec:fetching-filtering')]
    public function aComparisonThroughAPathCorrelatesItsInnermostExistsWithTheRow(): void
    {
        $select = $this->trackSelect('filter[afterLabel]');

        // One over the row itself under an alias, then one per relation of the path.
        self::assertSame(3, \substr_count($select, 'exists'));
        self::assertStringContainsString('from "mf_tracks" as "jsonapi_column_0" where "jsonapi_column_0"."id" = "mf_tracks"."id"', $select);
        self::assertStringContainsString('"jsonapi_column_0"."title" > "mf_labels"."name"', $select);
        // The label's scope applies inside the path.
        self::assertStringContainsString('"mf_labels"."hidden" = ?', $select);
    }

    #[Test]
    #[Group('spec:fetching-filtering')]
    public function falseBindsOnlyTheValuesOfTheConditionsWheres(): void
    {
        // The child's join binds a value ahead of its where's; the toggle drops the join.
        self::assertSame(['1', '2', '5'], $this->trackIds('filter[mixedLate]=true'));
        self::assertSame(['3', '4', '6'], $this->trackIds('filter[mixedLate]=false'));
    }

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
        Schema::create('mf_labels', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
            $table->boolean('hidden');
        });
        Schema::create('mf_albums', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title');
            $table->unsignedInteger('label_id')->nullable();
            $table->string('archived')->nullable();
            $table->unsignedInteger('lead_id')->nullable();
        });
        Schema::create('mf_tracks', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('title');
            $table->integer('mix')->nullable();
            $table->integer('master')->nullable();
            $table->unsignedInteger('album_id')->nullable();
            $table->unsignedInteger('previous_id')->nullable();
            $table->unsignedInteger('original_id')->nullable();
        });

        foreach (MatchFiltersServiceProvider::labels() as $id => $row) {
            DB::table('mf_labels')->insert(['id' => $id, ...$row]);
        }
        foreach (MatchFiltersServiceProvider::albums() as $id => $row) {
            DB::table('mf_albums')->insert(['id' => $id, 'title' => $row['title'], 'label_id' => $row['label'], 'archived' => $row['archived'], 'lead_id' => $row['lead']]);
        }
        foreach (MatchFiltersServiceProvider::tracks() as $id => $row) {
            DB::table('mf_tracks')->insert(['id' => $id, 'title' => $row['title'], 'mix' => $row['mix'], 'master' => $row['master'], 'album_id' => $row['album'], 'previous_id' => $row['previous'], 'original_id' => $row['original']]);
        }
    }

    /**
     * The one query that selects the tracks `$query` answers with, lower-cased.
     */
    private function trackSelect(string $query): string
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->trackIds($query);
        DB::disableQueryLog();

        $selects = [];
        foreach (DB::getQueryLog() as $entry) {
            $sql = \strtolower((string) $entry['query']);
            if (\str_starts_with($sql, 'select "mf_tracks"."id" from "mf_tracks"')) {
                $selects[] = $sql;
            }
        }

        self::assertCount(1, $selects, 'one query selects the tracks');

        return $selects[0];
    }
}
