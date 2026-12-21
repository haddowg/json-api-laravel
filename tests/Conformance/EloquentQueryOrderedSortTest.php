<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Workbench\App\Models\ScoreTeam;
use Workbench\App\Providers\QueryOrderedSortConformanceServiceProvider;
use Workbench\Database\Seeders\ScoreTeamSeeder;

/**
 * The cursor pages and rendered first pages of {@see KeysetSortConformanceTestCase}, ordered
 * by {@see \Workbench\App\QueryOrderedSorts\QueryTeamSort}, which builds its own expressions
 * with no sort arm registered. They order exactly as the arm does. Offset pages order by the
 * same expressions, a missing value last ascending and first descending, and the id ascending
 * on a tie.
 *
 * Team 1 mentors teams 2, 3 and 4, team 3 mentors team 5 and team 4 mentors team 6.
 *
 * @internal
 */
#[CoversNothing]
final class EloquentQueryOrderedSortTest extends KeysetSortConformanceTestCase
{
    private const array OFFSET_ORDERS = [
        'topScore' => ['6', '3', '1', '4', '2', '5'],
        '-topScore' => ['2', '5', '1', '4', '3', '6'],
        'tier' => ['1', '6', '2', '5', '3', '4'],
        '-tier' => ['3', '4', '2', '5', '1', '6'],
        'points' => ['6', '2', '1', '4', '5', '3'],
        '-points' => ['3', '5', '4', '1', '2', '6'],
        'label' => ['1', '2', '3', '4', '5', '6'],
        '-label' => ['6', '5', '4', '3', '2', '1'],
        // Points of 8 or more score 1, and the rest 0, a missing value included.
        '-strong,id' => ['4', '5', '1', '2', '3', '6'],
        'tier,-topScore' => ['1', '6', '2', '5', '4', '3'],
    ];

    protected function conformanceServiceProvider(): string
    {
        return QueryOrderedSortConformanceServiceProvider::class;
    }

    /**
     * Orders by the mentor's name, by a join the sort adds (`mentorName`) and through the
     * `mentor` relation (`mentorLabel`), alone and beside other self-applying sorts, by page
     * number and by cursor. Teams 2, 3 and 4 are alpha's, 5 charlie's and 6 delta's, and team 1
     * has no mentor. The joining sort orders a missing name as the largest value on both kinds
     * of page; a numbered page ordered by the relation's field leaves it where SQLite puts it,
     * first ascending. Teams 4 and 5 are strong.
     */
    private const array MENTOR_ORDERS = [
        'mentorName,id' => [['2', '3', '4', '5', '6', '1'], ['2', '3', '4', '5', '6', '1']],
        '-mentorName,id' => [['1', '6', '5', '2', '3', '4'], ['1', '6', '5', '2', '3', '4']],
        '-strong,mentorName,id' => [['4', '5', '2', '3', '6', '1'], ['4', '5', '2', '3', '6', '1']],
        'mentorLabel,id' => [['1', '2', '3', '4', '5', '6'], ['2', '3', '4', '5', '6', '1']],
        'strong,mentorLabel,-id' => [['1', '3', '2', '6', '4', '5'], ['3', '2', '6', '1', '4', '5']],
        'mentorLabel,strong,-id' => [['1', '3', '2', '4', '5', '6'], ['3', '2', '4', '5', '6', '1']],
        'mentorName,mentorLabel,points' => [['2', '4', '3', '5', '6', '1'], ['2', '4', '3', '5', '6', '1']],
    ];

    /**
     * A numbered page orders a missing value as the largest, so it comes first by points
     * descending, where a sort arm leaves it where the engine puts it. Strong teams come last
     * by a bound expression, then by points, and mentored teams by their mentor's name,
     * through a join the sort adds.
     */
    protected function renderedPages(): array
    {
        $pages = parent::renderedPages();
        $pages['/api/scoreDivisions/1']['pointedTeams'] = [['3', '5'], ['4', '1']];
        $pages['/api/scoreLeagues/1']['pointedTeams'] = [['3', '5'], ['4', '1']];
        $pages['/api/scoreLeagues/1']['pointedSlots'] = [['3', '5'], ['4', '1']];
        foreach (['/api/scoreConferences/1', '/api/scoreCups/1'] as $parent) {
            $pages[$parent]['strongTeams'] = [['6', '2'], ['1', '3']];
            $pages[$parent]['strongCursor'] = [['6', '2'], ['1', '3']];
            $pages[$parent]['mentoredTeams'] = [['2', '3'], ['4', '5']];
            $pages[$parent]['mentoredCursor'] = [['2', '3'], ['4', '5']];
        }

        return $pages;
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
        $this->loadMigrationsFrom(\dirname(__DIR__, 2) . '/workbench/database/migrations');
    }

    protected function seedConformanceData(): void
    {
        (new ScoreTeamSeeder())->run();
        ScoreTeam::query()->whereIn('id', [2, 3, 4])->update(['mentor_id' => 1]);
        ScoreTeam::query()->whereKey(5)->update(['mentor_id' => 3]);
        ScoreTeam::query()->whereKey(6)->update(['mentor_id' => 4]);
    }

    #[Test]
    #[Group('spec:fetching-pagination')]
    #[Group('spec:fetching-sorting')]
    public function offsetPagesOrderByTheSameExpression(): void
    {
        foreach (self::OFFSET_ORDERS as $sort => $expected) {
            $ids = [];
            foreach ([1, 2, 3] as $number) {
                \array_push($ids, ...$this->ids('/api/scoreDivisions/1/pointedTeams?sort=' . $sort . '&page[number]=' . $number . '&page[size]=2'));
            }

            self::assertSame($expected, $ids, $sort);
        }
    }

    #[Test]
    #[Group('spec:fetching-pagination')]
    #[Group('spec:fetching-sorting')]
    public function aJoiningSortAndASortThroughARelationOrderPagesByNumberAndByCursor(): void
    {
        foreach (self::MENTOR_ORDERS as $sort => [$byNumber, $byCursor]) {
            $numbered = [];
            foreach ([1, 2, 3] as $number) {
                \array_push($numbered, ...$this->ids('/api/scoreDivisions/1/pointedTeams?sort=' . $sort . '&page[number]=' . $number . '&page[size]=2'));
            }
            self::assertSame($byNumber, $numbered, $sort . ', by number');

            $path = '/api/scoreTeams?sort=' . $sort . '&page[size]=2';
            $cursor = $this->ids($path);
            for ($page = 1; $page < 3; ++$page) {
                $path = $this->next($path);
                \array_push($cursor, ...$this->ids($path));
            }
            self::assertSame($byCursor, $cursor, $sort . ', by cursor');
        }
    }

    #[Test]
    #[Group('spec:fetching-relationships')]
    #[Group('spec:fetching-pagination')]
    public function aBoundOrJoiningDefaultOrderOrdersEveryPageOfTheRelatedCollection(): void
    {
        $orders = [
            'strongTeams' => ['6', '2', '1', '3', '4', '5'],
            'strongCursor' => ['6', '2', '1', '3', '4', '5'],
            'mentoredTeams' => ['2', '3', '4', '5', '6', '1'],
            'mentoredCursor' => ['2', '3', '4', '5', '6', '1'],
        ];
        foreach (['/api/scoreConferences/1/', '/api/scoreCups/1/'] as $parent) {
            foreach ($orders as $relation => $expected) {
                $path = $parent . $relation;
                $ids = $this->ids($path);
                for ($page = 1; $page < 3; ++$page) {
                    $path = $this->next($path);
                    \array_push($ids, ...$this->ids($path));
                }

                self::assertSame($expected, $ids, $parent . $relation);
            }
        }
    }

    #[Test]
    #[Group('spec:fetching-pagination')]
    public function aCountedPageCountsPastAnExpressionsBinding(): void
    {
        $document = $this->fetch('/api/scoreDivisions/1/countedTeams?sort=-strong,id&page[number]=1&page[size]=2');

        self::assertSame(['4', '5'], self::idsOf($document['data'] ?? null));
        self::assertSame(6, Arr::get($document, 'meta.page.total'), (string) \json_encode($document['meta'] ?? null));
    }

    #[Test]
    #[Group('spec:fetching-includes')]
    public function numberedIncludesWindowTheExpressionInOneQuery(): void
    {
        $rendered = [
            // Through the join table, plain and carrying pivot fields.
            '/api/scoreLeagues/1?include=pointedTeams,pointedSlots' => ['pointedTeams', 'pointedSlots'],
            // Through the foreign key.
            '/api/scoreDivisions/1?include=pointedTeams' => ['pointedTeams'],
        ];
        foreach ($rendered as $path => $relations) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $document = $this->fetch($path);
            DB::disableQueryLog();

            foreach ($relations as $relation) {
                self::assertSame(['3', '5'], self::idsOf(Arr::get($document, 'data.relationships.' . $relation . '.data')), $path . ' ' . $relation);
            }

            $statements = \array_map(static fn(array $entry): string => \strtolower((string) $entry['query']), DB::getQueryLog());
            // One window per relation ordered by points, and no query per parent.
            $windows = \array_filter($statements, static fn(string $sql): bool => \str_contains($sql, 'row_number() over') && \str_contains($sql, 'coalesce('));
            self::assertCount(\count($relations), $windows, $path . "\n" . \implode("\n", $statements));
        }
    }

    #[Test]
    #[Group('spec:fetching-includes')]
    #[Group('spec:fetching-sorting')]
    public function aCountOverTheModelsOwnTableReadsTheOuterRow(): void
    {
        // Teams 3 and 4 mentor one team each, team 2 none.
        $document = $this->fetch('/api/scoreTeams/1?include=pupils');
        self::assertSame(['3', '4'], self::idsOf(Arr::get($document, 'data.relationships.pupils.data')));

        self::assertSame(['3', '4', '2'], $this->ids('/api/scoreTeams/1/pupils?sort=-pupilCount&page[number]=1&page[size]=3'));
        self::assertSame(['2', '3', '4'], $this->ids('/api/scoreTeams/1/pupils?sort=pupilCount&page[number]=1&page[size]=3'));
        self::assertSame(['1', '3', '4', '2', '5', '6'], \array_merge(
            $this->ids('/api/scoreTeams?sort=-pupilCount,id&page[size]=3'),
            $this->ids($this->next('/api/scoreTeams?sort=-pupilCount,id&page[size]=3')),
        ));
    }

    /**
     * @return list<string>
     */
    private function ids(string $path): array
    {
        return self::idsOf($this->fetch($path)['data'] ?? null);
    }

    private function next(string $path): string
    {
        $next = Arr::get($this->fetch($path), 'links.next');
        $next = \is_array($next) ? ($next['href'] ?? null) : $next;
        self::assertIsString($next, $path);
        $query = \parse_url($next, \PHP_URL_QUERY);

        return (string) \parse_url($next, \PHP_URL_PATH) . (\is_string($query) ? '?' . $query : '');
    }

    /**
     * @return array<mixed>
     */
    private function fetch(string $path): array
    {
        $response = $this->get($path, ['Accept' => self::MEDIA_TYPE]);
        self::assertSame(200, $response->getStatusCode(), $path . ': ' . $response->getContent());
        $document = $response->json();
        self::assertIsArray($document);

        return $document;
    }

    /**
     * @return list<string>
     */
    private static function idsOf(mixed $data): array
    {
        self::assertIsArray($data);
        $ids = [];
        foreach ($data as $resource) {
            self::assertIsArray($resource);
            self::assertIsString($resource['id'] ?? null);
            $ids[] = $resource['id'];
        }

        return $ids;
    }
}
