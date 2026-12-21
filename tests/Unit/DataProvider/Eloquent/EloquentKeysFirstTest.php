<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Unit\DataProvider\Eloquent;

use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApi\Collection\CursorCollectionResult;
use haddowg\JsonApi\Operation\QueryParameters;
use haddowg\JsonApi\Pagination\CursorBoundary;
use haddowg\JsonApi\Pagination\CursorCodec;
use haddowg\JsonApi\Pagination\CursorWindow;
use haddowg\JsonApi\Pagination\OffsetWindow;
use haddowg\JsonApi\Pagination\WindowInterface;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Sort\KeysetSortInterface;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApi\Resource\Sort\SortInterface;
use haddowg\JsonApiLaravel\DataProvider\CollectionCriteria;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\AppliesToEloquentQueryBuilder;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentKeysetExpression;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentKeysetSortArmInterface;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentSortArmInterface;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\JoinsWithoutRepeatingRows;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\KeysFirst;
use haddowg\JsonApiLaravel\Tests\Eloquent\EloquentTestCase;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany as EloquentHasMany;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Workbench\App\Models\CursorBoard;
use Workbench\App\Models\CursorGroup;
use Workbench\App\Models\CursorWidget;
use Workbench\Database\Seeders\CursorBoardSeeder;
use Workbench\Database\Seeders\CursorGroupSeeder;
use Workbench\Database\Seeders\CursorWidgetSeeder;

/**
 * Every list read first selects its rows' keys, with the values it orders or partitions by
 * that it reads off a row before loading it, then loads the rows by key in the keys query's
 * order.
 *
 * @internal
 */
#[CoversClass(KeysFirst::class)]
#[CoversClass(EloquentDataProvider::class)]
final class EloquentKeysFirstTest extends EloquentTestCase
{
    /**
     * The columns a keys query over the widgets may select: the key, the group a to-many
     * include partitions by, the join row of the board pivot, and the priority a cursor page
     * ordered by it mints from.
     */
    private const array KEY_COLUMNS = [
        '"cursor_widgets"."id"',
        '"cursor_widgets"."group_id"',
        '"cursor_widgets"."priority"',
        '"cursor_board_widget"."board_id" as "pivot_board_id"',
        '"cursor_board_widget"."widget_id" as "pivot_widget_id"',
        '"cursor_board_widget"."position" as "pivot_position"',
    ];

    /**
     * The widgets the next keys query over the widgets deletes once it has run.
     *
     * @var int|list<int>|null
     */
    private int|array|null $deleteAfterKeys = null;

    protected function setUp(): void
    {
        parent::setUp();
        (new CursorWidgetSeeder())->run();
        (new CursorGroupSeeder())->run();
        (new CursorBoardSeeder())->run();

        DB::listen(function (QueryExecuted $query): void {
            $id = $this->deleteAfterKeys;
            if ($id !== null && \str_contains($query->sql, 'select "cursor_widgets"."id"')) {
                $this->deleteAfterKeys = null;
                DB::table('cursor_widgets')->whereIn('id', (array) $id)->delete();
            }
        });
    }

    #[Test]
    public function aRowGoneBeforeItLoadsLeavesThePageShortAndStillReportsTheNextPage(): void
    {
        $provider = $this->provider();
        $group = CursorGroup::query()->findOrFail(1);
        $board = CursorBoard::query()->findOrFail(1);
        $groups = \array_values(CursorGroup::query()->orderBy('id')->get()->all());
        $widgets = HasMany::make('widgets', 'cursorWidgets')->build();
        $pivot = BelongsToMany::make('widgets', 'cursorWidgets')->fields(Integer::make('position'))->build();

        // Each read's page holds three rows and its keys query reads a fourth; the named widget
        // goes between the keys query and the load.
        $reads = [
            'offset page' => [7, ['2', '5'], fn(): CollectionResult => $provider->fetchCollection('cursorWidgets', $this->byPriority(new OffsetWindow(0, 3)))],
            'cursor page' => [7, ['2', '5'], fn(): CollectionResult => $provider->fetchCollection('cursorWidgets', $this->byPriority(new CursorWindow(3)))],
            'related cursor page' => [7, ['2', '5'], fn(): CollectionResult => $provider->fetchRelatedCollection('cursorWidgets', $group, $widgets, $this->byPriority(new CursorWindow(3)), $this->request())],
            'pivot page' => [7, ['2', '5'], fn(): CollectionResult => $provider->fetchRelatedPivotCollection('cursorWidgets', $board, $pivot, $this->byPriority(new OffsetWindow(0, 3)), $this->request())],
            'windowed include' => [2, ['7', '5'], fn(): CollectionResult => $provider->fetchRelatedCollectionBatch('cursorGroups', $groups, $widgets, $this->byPriority(new OffsetWindow(0, 3)), $this->request())->for('1')],
            'cursor include' => [5, ['2', '7'], fn(): CollectionResult => $provider->fetchRelatedCollectionBatch('cursorGroups', $groups, $widgets, $this->byPriority(new CursorWindow(3)), $this->request())->for('1')],
        ];

        foreach ($reads as $name => [$gone, $expected, $read]) {
            $row = (array) DB::table('cursor_widgets')->where('id', $gone)->first();
            $this->deleteAfterKeys = $gone;
            $result = $read();
            DB::table('cursor_widgets')->insert($row);

            self::assertNull($this->deleteAfterKeys, $name);
            self::assertSame($expected, $this->ids($result), $name);
            self::assertTrue($result->hasMore, $name);
        }
    }

    #[Test]
    public function anIncludeUnderAJoinThatRepeatsRowsNumbersDistinctKeysSoEachPageIsFull(): void
    {
        DB::table('cursor_board_widget')->insert([
            ['board_id' => 2, 'widget_id' => 1, 'position' => 1],
            ['board_id' => 2, 'widget_id' => 2, 'position' => 2],
        ]);
        $provider = $this->provider();
        $groups = \array_values(CursorGroup::query()->orderBy('id')->get()->all());
        $widgets = HasMany::make('widgets', 'cursorWidgets')->build();

        [$batch, $statements] = $this->statements(fn() => $provider->fetchRelatedCollectionBatch('cursorGroups', $groups, $widgets, $this->onBoards(new OffsetWindow(0, 3)), $this->request()));
        self::assertSame(['1', '2', '3'], $this->ids($batch->for('1')));
        self::assertTrue($batch->for('1')->hasMore);
        self::assertSame(['6', '8'], $this->ids($batch->for('2')));
        self::assertStringContainsString('from (select distinct "cursor_widgets"."id"', $statements[0]);

        $counted = $provider->fetchRelatedCollectionBatch('cursorGroups', $groups, $widgets, $this->onBoards(new OffsetWindow(0, 3), wantsCount: true), $this->request());
        self::assertSame(['1', '2', '3'], $this->ids($counted->for('1')));
        self::assertSame(6, $counted->for('1')->total);
        self::assertSame(2, $counted->for('2')->total);

        $cursor = $provider->fetchRelatedCollectionBatch('cursorGroups', $groups, $widgets, $this->onBoards(new CursorWindow(3)), $this->request());
        self::assertSame(['1', '2', '3'], $this->ids($cursor->for('1')));
        self::assertTrue($cursor->for('1')->hasMore);
    }

    #[Test]
    public function aModelsDefaultCountsStayOffTheKeysQueryUnlessTheReadSortsByThem(): void
    {
        $provider = $this->provider();
        [$result, $statements] = $this->statements(fn(): CollectionResult => $provider->fetchCollection('countedGroups', $this->firstTwo([], [])));
        self::assertStringNotContainsString('count(', $statements[0]);
        self::assertStringContainsString('as "widgets_count"', $statements[1]);
        self::assertSame([6, 2], \array_map(static fn(object $row): mixed => $row instanceof Model ? $row->getAttribute('widgets_count') : null, \iterator_to_array($result->items, false)));

        [$result, $statements] = $this->statements(fn(): CollectionResult => $provider->fetchCollection('countedGroups', $this->firstTwo(['fewestWidgets'], [new KeysFirstFewestWidgetsSort()])));
        self::assertStringContainsString('as "widgets_count"', $statements[0]);
        self::assertSame(['2', '1'], $this->ids($result));
    }

    #[Test]
    public function aPageWhoseRowsAreAllGoneBeforeTheirLoadStillMintsItsNextCursor(): void
    {
        $provider = $this->provider();

        // By negated priority the first page is 1, 4 and 5, then 8, 2 and 7; the custom level's
        // cursor value comes from the keys query, so the page mints with no row to read it off.
        $this->deleteAfterKeys = [1, 4, 5];
        $first = $provider->fetchCollection('cursorWidgets', $this->sortedBy(new KeysFirstNegatedPrioritySort(), new CursorWindow(3)));
        self::assertNull($this->deleteAfterKeys);
        self::assertSame([], $this->ids($first));
        self::assertInstanceOf(CursorCollectionResult::class, $first);
        self::assertTrue($first->hasMore);

        $next = $provider->fetchCollection('cursorWidgets', $this->sortedBy(new KeysFirstNegatedPrioritySort(), new CursorWindow(3, after: $this->boundary($first, after: true))));
        self::assertSame(['8', '2', '7'], $this->ids($next));
    }

    #[Test]
    public function aCustomCursorLevelMintsTheValueItsExpressionSelects(): void
    {
        // The sort's keysetValue() disagrees with its expression; the cursor carries the SQL value.
        $first = $this->provider()->fetchCollection('cursorWidgets', $this->sortedBy(new KeysFirstDisagreeingSort(), new CursorWindow(2)));

        self::assertSame(['1', '4'], $this->ids($first));
        self::assertSame(['negatedPriority' => -30, 'id' => 4], $this->boundary($first, after: true)->values);
    }

    #[Test]
    public function rowsASortLeavesTiedSplitAcrossPagesByKey(): void
    {
        $provider = $this->provider();
        $group = CursorGroup::query()->findOrFail(1);
        $widgets = HasMany::make('widgets', 'cursorWidgets')->build();
        $byCategory = static fn(string $sort, int $offset): CollectionCriteria => new CollectionCriteria(
            new QueryParameters([], [], [$sort], [], []),
            sorts: [SortByField::make('category')],
            window: new OffsetWindow($offset, 3),
        );

        // Guides are 1, 2, 4 and 7, news 3, 5, 6 and 8: a tie crosses each page boundary.
        [$first, $statements] = $this->statements(fn(): CollectionResult => $provider->fetchCollection('cursorWidgets', $byCategory('category', 0)));
        self::assertSame(['1', '2', '4'], $this->ids($first));
        self::assertStringContainsString('order by CASE WHEN "cursor_widgets"."category" IS NULL THEN 1 ELSE 0 END asc, "cursor_widgets"."category" asc, "cursor_widgets"."id" asc limit 4', $statements[0]);
        self::assertSame(['7', '3', '5'], $this->ids($provider->fetchCollection('cursorWidgets', $byCategory('category', 3))));
        self::assertSame(['3', '5', '6'], $this->ids($provider->fetchCollection('cursorWidgets', $byCategory('-category', 0))));
        self::assertSame(['8', '1', '2'], $this->ids($provider->fetchCollection('cursorWidgets', $byCategory('-category', 3))));

        // Group 1 holds guides 1, 2, 4 and 7 and news 3 and 5.
        self::assertSame(['1', '2', '4'], $this->ids($provider->fetchRelatedCollection('cursorWidgets', $group, $widgets, $byCategory('category', 0), $this->request())));
        self::assertSame(['7', '3', '5'], $this->ids($provider->fetchRelatedCollection('cursorWidgets', $group, $widgets, $byCategory('category', 3), $this->request())));
    }

    #[Test]
    public function aListWithNoSortReadsItsKeysInKeyOrder(): void
    {
        [$result, $statements] = $this->statements(fn(): CollectionResult => $this->provider()->fetchCollection('cursorWidgets', new CollectionCriteria(new QueryParameters([], [], [], [], []), window: new OffsetWindow(0, 3))));

        self::assertSame(['1', '2', '3'], $this->ids($result));
        self::assertStringContainsString('order by "cursor_widgets"."id" asc limit 4', $statements[0]);
    }

    #[Test]
    public function aDistinctKeysQueryOrdersByTheValuesItSelects(): void
    {
        $provider = $this->provider();

        [, $statements] = $this->statements(fn(): CollectionResult => $provider->fetchCollection('cursorWidgets', $this->onBoards(new OffsetWindow(0, 3))));
        self::assertStringStartsWith('select distinct "cursor_widgets"."id", ("cursor_widgets"."id") as "jsonapi_order_0" from', $statements[0]);
        self::assertStringContainsString('order by "jsonapi_order_0" asc limit 4', $statements[0]);

        [, $statements] = $this->statements(fn(): CollectionResult => $provider->fetchCollection('cursorWidgets', $this->sortedBy(new KeysFirstNegatedPrioritySort(), new CursorWindow(3), ['onBoards' => '1,2'])));
        self::assertStringContainsString('order by "jsonapi_order_0" asc, "jsonapi_order_1" asc, "jsonapi_order_2" asc, "jsonapi_order_3" asc limit 4', $statements[0]);
        self::assertStringContainsString('(CASE WHEN (cursor_widgets.priority * -1) IS NULL THEN 1 ELSE 0 END) as "jsonapi_order_0"', $statements[0]);
    }

    #[Test]
    public function aJoinAnArmDeclaresNeverRepeatsARowNeedsNoDistinct(): void
    {
        [$result, $statements] = $this->statements(fn(): CollectionResult => $this->provider()->fetchCollection('cursorWidgets', new CollectionCriteria(
            new QueryParameters([], [], ['id'], ['inGroup' => 'alpha'], []),
            [new KeysFirstInGroupFilter()],
            [SortByField::make('id')],
            new OffsetWindow(0, 3),
        )));

        self::assertSame(['1', '2', '3'], $this->ids($result));
        self::assertStringStartsWith('select "cursor_widgets"."id" from "cursor_widgets" inner join', $statements[0]);
    }

    #[Test]
    public function aKeyAnOrderingJoinRepeatsIsPlacedOnceWhereItFirstAppears(): void
    {
        // Widgets 1 and 2 sit on both boards, so ordering by their positions reads each twice.
        DB::table('cursor_board_widget')->insert([
            ['board_id' => 2, 'widget_id' => 1, 'position' => 1],
            ['board_id' => 2, 'widget_id' => 2, 'position' => 2],
        ]);
        $provider = $this->provider();
        $criteria = static fn(?WindowInterface $window): CollectionCriteria => new CollectionCriteria(
            new QueryParameters([], [], ['boardPosition'], [], []),
            sorts: [new KeysFirstBoardPositionSort()],
            window: $window,
        );

        // The page's four keys are 1, 2, 1 and 2, so it comes back two short.
        self::assertSame(['1', '2'], $this->ids($provider->fetchCollection('cursorWidgets', $criteria(new OffsetWindow(0, 4)))));
        self::assertSame(['1', '2', '3', '4', '5', '6', '7', '8'], $this->ids($provider->fetchCollection('cursorWidgets', $criteria(null))));
    }

    #[Test]
    public function theLoadQueryAppliesTheScopesARelationMethodAdds(): void
    {
        $provider = $this->provider();
        $group = KeysFirstGroup::query()->findOrFail(1);
        $widgets = HasMany::make('widgets', 'cursorWidgets')->build();

        [$related, $statements] = $this->statements(fn(): CollectionResult => $provider->fetchRelatedCollection('cursorWidgets', $group, $widgets, $this->byPriority(new OffsetWindow(0, 3)), $this->request()));
        self::assertSame(['2', '7', '1'], $this->ids($related));
        self::assertStringContainsString('"cursor_widgets"."id" != ?', $statements[1]);

        [$included, $statements] = $this->statements(fn(): CollectionResult => $provider->fetchRelatedCollectionBatch('cursorGroups', [$group], $widgets, $this->byPriority(null), $this->request())->for('1'));
        self::assertSame(['2', '7', '1', '4', '3'], $this->ids($included));
        self::assertStringContainsString('"cursor_widgets"."id" != ?', $statements[1]);
    }

    #[Test]
    public function everyListReadSelectsKeysThenLoadsTheRowsByKey(): void
    {
        $provider = $this->provider();
        $group = CursorGroup::query()->findOrFail(1);
        $board = CursorBoard::query()->findOrFail(1);
        $groups = \array_values(CursorGroup::query()->orderBy('id')->get()->all());
        $boards = \array_values(CursorBoard::query()->orderBy('id')->get()->all());
        $widgets = HasMany::make('widgets', 'cursorWidgets')->build();
        $pivot = BelongsToMany::make('widgets', 'cursorWidgets')->fields(Integer::make('position'))->build();

        $reads = [
            'offset page' => fn(): array => $this->ids($provider->fetchCollection('cursorWidgets', $this->byPriority(new OffsetWindow(0, 3)))),
            'unpaged' => fn(): array => $this->ids($provider->fetchCollection('cursorWidgets', $this->byPriority(null))),
            'cursor page' => fn(): array => $this->ids($provider->fetchCollection('cursorWidgets', $this->byPriority(new CursorWindow(3)))),
            'related page' => fn(): array => $this->ids($provider->fetchRelatedCollection('cursorWidgets', $group, $widgets, $this->byPriority(new OffsetWindow(0, 3)), $this->request())),
            'related cursor page' => fn(): array => $this->ids($provider->fetchRelatedCollection('cursorWidgets', $group, $widgets, $this->byPriority(new CursorWindow(3)), $this->request())),
            'pivot page' => fn(): array => $this->ids($provider->fetchRelatedPivotCollection('cursorWidgets', $board, $pivot, $this->byPriority(new OffsetWindow(0, 3)), $this->request())),
            'pivot cursor page' => fn(): array => $this->ids($provider->fetchRelatedPivotCollection('cursorWidgets', $board, $pivot, $this->byPriority(new CursorWindow(3)), $this->request())),
            'include' => fn(): array => $this->ids($provider->fetchRelatedCollectionBatch('cursorGroups', $groups, $widgets, $this->byPriority(null), $this->request())->for('1')),
            'windowed include' => fn(): array => $this->ids($provider->fetchRelatedCollectionBatch('cursorGroups', $groups, $widgets, $this->byPriority(new OffsetWindow(0, 3)), $this->request())->for('1')),
            'cursor include' => fn(): array => $this->ids($provider->fetchRelatedCollectionBatch('cursorGroups', $groups, $widgets, $this->byPriority(new CursorWindow(3)), $this->request())->for('1')),
            'pivot include' => fn(): array => $this->ids($provider->fetchRelatedCollectionBatch('cursorBoards', $boards, $pivot, $this->byPriority(new OffsetWindow(0, 3)), $this->request())->for('1')),
            'filtered rows' => fn(): array => $this->ids(new CollectionResult(\iterator_to_array($provider->eachFiltered('cursorWidgets', $this->byPriority(null), 3), false))),
        ];

        $expected = [
            'offset page' => ['2', '7', '5'],
            'unpaged' => ['2', '7', '5', '8', '1', '4', '3', '6'],
            'cursor page' => ['2', '7', '5'],
            'related page' => ['2', '7', '5'],
            'related cursor page' => ['2', '7', '5'],
            'pivot page' => ['2', '7', '5'],
            'pivot cursor page' => ['2', '7', '5'],
            'include' => ['2', '7', '5', '1', '4', '3'],
            'windowed include' => ['2', '7', '5'],
            'cursor include' => ['2', '7', '5'],
            'pivot include' => ['2', '7', '5'],
            'filtered rows' => ['1', '2', '3', '4', '5', '6', '7', '8'],
        ];

        foreach ($reads as $name => $read) {
            [$ids, $statements] = $this->statements($read);
            self::assertSame($expected[$name], $ids, $name);

            $keys = \array_values(\array_filter($statements, static fn(string $sql): bool => !self::isLoad($sql) && \str_contains($sql, 'from "cursor_widgets"')));
            $loads = \array_values(\array_filter($statements, self::isLoad(...)));
            self::assertNotSame([], $keys, $name);
            self::assertNotSame([], $loads, $name);

            foreach ($keys as $sql) {
                foreach (self::projection($sql) as $column) {
                    self::assertContains($column, self::KEY_COLUMNS, $name . ': ' . $sql);
                }
            }
        }
    }

    #[Test]
    public function aPivotPageCarriesEachMembersJoinRowOntoItsLoadedRow(): void
    {
        $result = $this->provider()->fetchRelatedPivotCollection(
            'cursorWidgets',
            CursorBoard::query()->findOrFail(1),
            BelongsToMany::make('widgets', 'cursorWidgets')->fields(Integer::make('position'))->build(),
            $this->byPriority(new OffsetWindow(0, 3)),
            $this->request(),
        );

        self::assertSame(['2' => ['position' => 20], '7' => ['position' => 70], '5' => ['position' => 50]], $result->pivotMap);
        foreach ($result->items as $row) {
            self::assertInstanceOf(CursorWidget::class, $row);
            self::assertNotNull($row->getAttribute('category'));
        }
    }

    #[Test]
    public function aJoinThatRepeatsRowsStillFillsEachPage(): void
    {
        // Widgets 1 and 2 sit on both boards, so the join reads them twice.
        DB::table('cursor_board_widget')->insert([
            ['board_id' => 2, 'widget_id' => 1, 'position' => 1],
            ['board_id' => 2, 'widget_id' => 2, 'position' => 2],
        ]);
        $provider = $this->provider();

        $first = $provider->fetchCollection('cursorWidgets', $this->onBoards(new OffsetWindow(0, 3), wantsCount: true));
        self::assertSame(['1', '2', '3'], $this->ids($first));
        self::assertSame(8, $first->total);
        self::assertSame(['4', '5', '6'], $this->ids($provider->fetchCollection('cursorWidgets', $this->onBoards(new OffsetWindow(3, 3)))));

        $cursor = $provider->fetchCollection('cursorWidgets', $this->onBoards(new CursorWindow(3), wantsCount: true));
        self::assertSame(['1', '2', '3'], $this->ids($cursor));
        self::assertSame(8, $cursor->total);
        $next = $provider->fetchCollection('cursorWidgets', $this->onBoards(new CursorWindow(3, after: $this->boundary($cursor, after: true))));
        self::assertSame(['4', '5', '6'], $this->ids($next));

        self::assertSame(
            ['1', '2', '3', '4', '5', '6', '7', '8'],
            $this->ids(new CollectionResult(\iterator_to_array($provider->eachFiltered('cursorWidgets', $this->onBoards(null), 2), false))),
        );
    }

    #[Test]
    public function aCursorOverAComputedSortMintsFromTheKeysRow(): void
    {
        $provider = $this->provider();

        // By group name, then id: alpha holds 1, 2, 3, 4, 5 and 7, beta 6 and 8.
        $pages = $this->walk($provider, new KeysFirstGroupNameSort());
        self::assertSame([['1', '2', '3'], ['4', '5', '7'], ['6', '8']], $pages);

        // By negated priority, read from the keys query: 30s, 20s, 10s, then the nulls.
        $pages = $this->walk($provider, new KeysFirstNegatedPrioritySort());
        self::assertSame([['1', '4', '5'], ['8', '2', '7'], ['3', '6']], $pages);
    }

    #[Test]
    public function theKeysQuerySelectsTheValueAComputedCursorLevelReadsFromTheQuery(): void
    {
        [$result, $statements] = $this->statements(fn(): CollectionResult => $this->provider()->fetchCollection('cursorWidgets', $this->sortedBy(new KeysFirstGroupNameSort(), new CursorWindow(3))));

        $keys = \array_values(\array_filter($statements, static fn(string $sql): bool => !self::isLoad($sql)));
        self::assertCount(1, $keys);
        self::assertStringStartsWith('select "cursor_widgets"."id", ((select name from cursor_groups where cursor_groups.id = cursor_widgets.group_id)) as "jsonapi_keyset_0" from', $keys[0]);

        foreach ($result->items as $row) {
            self::assertInstanceOf(Model::class, $row);
            self::assertArrayNotHasKey('jsonapi_keyset_0', $row->getAttributes());
        }
    }

    /**
     * Every page of a cursor walk over `$sort`, forward and then back from the last page.
     *
     * @return list<list<string>>
     */
    private function walk(EloquentDataProvider $provider, KeysetSortInterface $sort): array
    {
        $pages = [];
        $window = new CursorWindow(3);
        do {
            $page = $provider->fetchCollection('cursorWidgets', $this->sortedBy($sort, $window));
            self::assertInstanceOf(CursorCollectionResult::class, $page);
            $pages[] = $this->ids($page);
            $window = new CursorWindow(3, after: $this->boundary($page, after: true));
        } while ($page->hasMore);

        $back = $provider->fetchCollection('cursorWidgets', $this->sortedBy($sort, new CursorWindow(3, before: $this->boundary($page, after: false))));
        self::assertSame($pages[\count($pages) - 2], $this->ids($back));

        return $pages;
    }

    private function provider(): EloquentDataProvider
    {
        return new EloquentDataProvider([
            'cursorGroups' => CursorGroup::class,
            'cursorWidgets' => CursorWidget::class,
            'cursorBoards' => CursorBoard::class,
            'countedGroups' => KeysFirstCountedGroup::class,
        ], sortArms: [new KeysFirstComputedSortArm(), new KeysFirstBoardPositionArm(), new KeysFirstFewestWidgetsArm()]);
    }

    /**
     * @param list<string>        $sort
     * @param list<SortInterface> $sorts
     */
    private function firstTwo(array $sort, array $sorts): CollectionCriteria
    {
        return new CollectionCriteria(new QueryParameters([], [], $sort, [], []), sorts: $sorts, window: new OffsetWindow(0, 2));
    }

    private function byPriority(?WindowInterface $window): CollectionCriteria
    {
        return new CollectionCriteria(
            new QueryParameters([], [], ['priority'], [], []),
            sorts: [SortByField::make('priority')],
            window: $window,
        );
    }

    /**
     * @param array<string, string> $filter
     */
    private function sortedBy(KeysetSortInterface $sort, CursorWindow $window, array $filter = []): CollectionCriteria
    {
        return new CollectionCriteria(
            new QueryParameters([], [], [$sort->key()], $filter, []),
            $filter !== [] ? [new KeysFirstOnBoardsFilter()] : [],
            sorts: [$sort],
            window: $window,
        );
    }

    private function onBoards(?WindowInterface $window, bool $wantsCount = false): CollectionCriteria
    {
        return new CollectionCriteria(
            new QueryParameters([], [], ['id'], ['onBoards' => '1,2'], []),
            [new KeysFirstOnBoardsFilter()],
            [SortByField::make('id')],
            $window,
            wantsCount: $wantsCount,
        );
    }

    /**
     * What `$read` returns, with the SQL it runs.
     *
     * @template T
     *
     * @param \Closure(): T $read
     *
     * @return array{T, list<string>}
     */
    private function statements(\Closure $read): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $result = $read();
        } finally {
            DB::disableQueryLog();
        }

        return [$result, \array_values(\array_map(static fn(array $entry): string => (string) $entry['query'], DB::getQueryLog()))];
    }

    private static function isLoad(string $sql): bool
    {
        return \str_starts_with($sql, 'select * from "cursor_widgets" where "cursor_widgets"."id" in (');
    }

    /**
     * The columns a keys query selects, inside the window that numbers it per parent.
     *
     * @return list<string>
     */
    private static function projection(string $sql): array
    {
        // A window's keys are its innermost select.
        $inner = \str_contains($sql, 'from (select ') ? \substr($sql, (int) \strrpos($sql, 'from (select ') + \strlen('from (')) : $sql;
        self::assertMatchesRegularExpression('/^select (.+?) from "cursor_widgets"/', $inner);
        \preg_match('/^select (.+?) from "cursor_widgets"/', $inner, $match);

        // The window's own partition and order values are selected under `jsonapi_` aliases.
        return \array_values(\array_filter(
            \explode(', ', $match[1] ?? ''),
            static fn(string $column): bool => \preg_match('/\) as "jsonapi_(parent|order_\d+)"$/', $column) !== 1,
        ));
    }

    /**
     * @param CollectionResult<object> $result
     */
    private function boundary(CollectionResult $result, bool $after): CursorBoundary
    {
        self::assertInstanceOf(CursorCollectionResult::class, $result);
        $token = $after ? $result->cursorAfter : $result->cursorBefore;
        self::assertIsString($token);

        return (new CursorCodec())->decode($token, $after ? 'page[after]' : 'page[before]');
    }

    /**
     * @param CollectionResult<object> $result
     *
     * @return list<string>
     */
    private function ids(CollectionResult $result): array
    {
        $ids = [];
        foreach ($result->items as $row) {
            self::assertInstanceOf(Model::class, $row);
            $key = $row->getKey();
            self::assertIsInt($key);
            $ids[] = (string) $key;
        }

        return $ids;
    }

    private function request(): JsonApiRequestInterface
    {
        return $this->createStub(JsonApiRequestInterface::class);
    }
}

/**
 * Widgets on any of the boards the value lists, through a join that reads a widget once per
 * board it sits on.
 *
 * @internal
 *
 * @implements AppliesToEloquentQueryBuilder<Model>
 */
final readonly class KeysFirstOnBoardsFilter implements AppliesToEloquentQueryBuilder
{
    public function key(): string
    {
        return 'onBoards';
    }

    public function constraints(): array
    {
        return [];
    }

    public function applyToQueryBuilder(Builder $query, mixed $value): void
    {
        $query->join('cursor_board_widget as on_board', 'on_board.widget_id', '=', 'cursor_widgets.id')
            ->whereIn('on_board.board_id', \explode(',', \is_string($value) ? $value : ''));
    }
}

/**
 * Orders widgets by their group's name, which the cursor reads from the query.
 *
 * @internal
 */
final readonly class KeysFirstGroupNameSort implements KeysetSortInterface
{
    public function key(): string
    {
        return 'groupName';
    }

    public function keysetValue(mixed $row): mixed
    {
        throw new \LogicException('The group name is read from the query.');
    }
}

/**
 * Orders widgets by their negated priority, which the cursor reads off the loaded row.
 *
 * @internal
 */
final readonly class KeysFirstNegatedPrioritySort implements KeysetSortInterface
{
    public function key(): string
    {
        return 'negatedPriority';
    }

    public function keysetValue(mixed $row): mixed
    {
        $priority = $row instanceof Model ? $row->getAttribute('priority') : null;

        return \is_int($priority) ? -$priority : null;
    }
}

/**
 * @internal
 *
 * @implements EloquentKeysetSortArmInterface<Model>
 */
final class KeysFirstComputedSortArm implements EloquentKeysetSortArmInterface
{
    public function supports(SortInterface $sort): bool
    {
        return $sort instanceof KeysFirstGroupNameSort || $sort instanceof KeysFirstNegatedPrioritySort || $sort instanceof KeysFirstDisagreeingSort;
    }

    public function apply(SortInterface $sort, Builder $query, bool $descending): void
    {
        throw new \LogicException('A cursor page never calls apply().');
    }

    public function keysetExpression(KeysetSortInterface $sort, Builder $query): EloquentKeysetExpression
    {
        return $sort instanceof KeysFirstGroupNameSort
            ? EloquentKeysetExpression::make('select name from cursor_groups where cursor_groups.id = cursor_widgets.group_id')->valueFromQuery()
            : EloquentKeysetExpression::make('cursor_widgets.priority * -1');
    }
}

/**
 * Widgets of the group the value names, through a join to the one group a widget holds.
 *
 * @internal
 *
 * @implements AppliesToEloquentQueryBuilder<Model>
 */
final readonly class KeysFirstInGroupFilter implements AppliesToEloquentQueryBuilder, JoinsWithoutRepeatingRows
{
    public function key(): string
    {
        return 'inGroup';
    }

    public function constraints(): array
    {
        return [];
    }

    public function applyToQueryBuilder(Builder $query, mixed $value): void
    {
        $query->join('cursor_groups as in_group', 'in_group.id', '=', 'cursor_widgets.group_id')
            ->where('in_group.name', \is_string($value) ? $value : '');
    }
}

/**
 * Orders widgets by each position they hold on a board, a to-many join.
 *
 * @internal
 */
final readonly class KeysFirstBoardPositionSort implements SortInterface
{
    public function key(): string
    {
        return 'boardPosition';
    }
}

/**
 * @internal
 *
 * @implements EloquentSortArmInterface<Model>
 */
final class KeysFirstBoardPositionArm implements EloquentSortArmInterface
{
    public function supports(SortInterface $sort): bool
    {
        return $sort instanceof KeysFirstBoardPositionSort;
    }

    public function apply(SortInterface $sort, Builder $query, bool $descending): void
    {
        $query->join('cursor_board_widget as by_position', 'by_position.widget_id', '=', 'cursor_widgets.id')
            ->orderBy('by_position.position', $descending ? 'desc' : 'asc');
    }
}

/**
 * A cursor group whose widgets relation adds a global scope hiding widget 5.
 *
 * @internal
 */
final class KeysFirstGroup extends Model
{
    public $timestamps = false;

    protected $table = 'cursor_groups';

    /**
     * @return EloquentHasMany<CursorWidget, $this>
     */
    public function widgets(): EloquentHasMany
    {
        return $this->hasMany(CursorWidget::class, 'group_id')
            ->withGlobalScope('notFive', static fn(Builder $query): Builder => $query->where('cursor_widgets.id', '!=', 5));
    }
}

/**
 * A cursor group that counts its widgets on every read.
 *
 * @internal
 */
final class KeysFirstCountedGroup extends Model
{
    public $timestamps = false;

    protected $table = 'cursor_groups';

    protected $withCount = ['widgets'];

    /**
     * @return EloquentHasMany<CursorWidget, $this>
     */
    public function widgets(): EloquentHasMany
    {
        return $this->hasMany(CursorWidget::class, 'group_id');
    }
}

/**
 * Orders groups by how many widgets they hold, fewest first.
 *
 * @internal
 */
final readonly class KeysFirstFewestWidgetsSort implements SortInterface
{
    public function key(): string
    {
        return 'fewestWidgets';
    }
}

/**
 * @internal
 *
 * @implements EloquentSortArmInterface<Model>
 */
final class KeysFirstFewestWidgetsArm implements EloquentSortArmInterface
{
    public function supports(SortInterface $sort): bool
    {
        return $sort instanceof KeysFirstFewestWidgetsSort;
    }

    public function apply(SortInterface $sort, Builder $query, bool $descending): void
    {
        $query->orderBy('widgets_count', $descending ? 'desc' : 'asc');
    }
}

/**
 * Orders widgets by their negated priority, as {@see KeysFirstNegatedPrioritySort} does, but
 * reads a different value in PHP.
 *
 * @internal
 */
final readonly class KeysFirstDisagreeingSort implements KeysetSortInterface
{
    public function key(): string
    {
        return 'negatedPriority';
    }

    public function keysetValue(mixed $row): mixed
    {
        return 'not the SQL value';
    }
}
