<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use haddowg\JsonApi\Resource\Field\Accessor;
use haddowg\JsonApi\Resource\Field\Mode;
use haddowg\JsonApiLaravel\DataProvider\DataProviderRegistry;
use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\Test;
use Workbench\App\LinkRows\HookedBoardResource;
use Workbench\App\Models\BoardItem;

/**
 * A `MorphToMany` declared with `identifiedByRows()` and `fillUsing()`: the declared link rows
 * drive its reads, `WhereMorph` among them, and the hook every write, so the persister never
 * writes its rows from a plan. Core refuses to plan one for such a relation, so a write that
 * reached the persister's link-row path would fail rather than pass. The pivot values and
 * positions a write sends land on the rows the hook leaves.
 */
abstract class HookedLinkRowsConformanceTestCase extends Orchestra
{
    public const string MEDIA_TYPE = 'application/vnd.api+json';

    /**
     * @return class-string
     */
    abstract protected function conformanceServiceProvider(): string;

    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $app['config'];
        $config->set('link_rows.hooked', true);
        $config->set('jsonapi.atomic_operations.enabled', true);

        return [JsonApiServiceProvider::class, $this->conformanceServiceProvider()];
    }

    /**
     * @param \Illuminate\Foundation\Application $app
     */
    protected function defineEnvironment($app): void
    {
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $app['config'];
        $config->set('jsonapi.base_uri', 'http://localhost/api');
    }

    protected function seedConformanceData(): void {}

    /**
     * Stores a link row naming the stored type `$type` on board `$board`.
     */
    abstract protected function storeItem(string $board, string $type, int $id): void;

    protected function setUp(): void
    {
        HookedBoardResource::$fills = [];
        parent::setUp();
        $this->seedConformanceData();
    }

    #[Test]
    public function aMorphFilterComparesTheDeclaredRows(): void
    {
        self::assertSame(['1'], $this->ids('/api/hooked-boards?filter[item][type]=notes&filter[item][id]=2'));
        self::assertSame([], $this->ids('/api/hooked-boards?filter[item][type]=notes&filter[item][id]=3'));
    }

    #[Test]
    public function everyStoredValueATypeMapsReadsAndFiltersAsThatType(): void
    {
        $this->storeItem('2', 'note', 3);

        self::assertSame(['notes:3'], $this->keys($this->read('/api/hooked-boards/2/relationships/items')->json('data')));
        self::assertSame(['2'], $this->ids('/api/hooked-boards?filter[item][type]=notes&filter[item][id]=3'));

        $response = $this->write('POST', '/api/hooked-boards/2/relationships/items', ['data' => [['type' => 'photos', 'id' => '1']]]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['notes:3', 'photos:1'], $this->keys($this->read('/api/hooked-boards/2/relationships/items')->json('data')));
        self::assertSame([[Mode::Add, ['photos:1']]], HookedBoardResource::$fills);
    }

    #[Test]
    public function theLinkageStillReadsTheDeclaredRowsInPositionOrder(): void
    {
        self::assertSame(['photos:1', 'photos:2', 'notes:1', 'notes:2'], $this->keys($this->read('/api/hooked-boards/1/relationships/items')->json('data')));
    }

    #[Test]
    public function anUpdateWritesThroughTheHookAndLandsThePivotOnItsRows(): void
    {
        $response = $this->write('PATCH', '/api/hooked-boards/2', ['data' => [
            'type' => 'hooked-boards',
            'id' => '2',
            'relationships' => ['items' => ['data' => [
                ['type' => 'notes', 'id' => '3', 'meta' => ['pivot' => ['label' => 'fresh']]],
                ['type' => 'photos', 'id' => '1'],
            ]]],
        ]]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        // Laravel hands a body's to-many to the hook as a replace.
        self::assertSame([[Mode::Replace, ['notes:3', 'photos:1']]], HookedBoardResource::$fills);
        self::assertSame(['notes:3' => [0, 'fresh'], 'photos:1' => [1, null]], $this->rows('2'));
    }

    #[Test]
    public function theRelationshipEndpointWritesThroughTheHookInEveryMode(): void
    {
        $response = $this->write('POST', '/api/hooked-boards/1/relationships/items', ['data' => [['type' => 'notes', 'id' => '3']]]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['photos:1', 'photos:2', 'notes:1', 'notes:2', 'notes:3'], \array_keys($this->rows('1')));

        $response = $this->write('DELETE', '/api/hooked-boards/1/relationships/items', ['data' => [['type' => 'photos', 'id' => '2']]]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['photos:1', 'notes:1', 'notes:2', 'notes:3'], \array_keys($this->rows('1')));

        $response = $this->write('PATCH', '/api/hooked-boards/1/relationships/items', ['data' => [['type' => 'notes', 'id' => '2'], ['type' => 'photos', 'id' => '1']]]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertSame(['notes:2' => [0, 'work'], 'photos:1' => [1, 'trip']], $this->rows('1'));
        self::assertSame(['notes:2', 'photos:1'], $this->keys($response->json('data')));

        self::assertSame([
            [Mode::Add, ['notes:3']],
            [Mode::Remove, ['photos:2']],
            [Mode::Replace, ['notes:2', 'photos:1']],
        ], HookedBoardResource::$fills);
    }

    #[Test]
    public function anAtomicBatchAddsAParentByLidAndWritesItsRowsThroughTheHook(): void
    {
        $response = $this->atomic([
            ['op' => 'add', 'data' => [
                'type' => 'hooked-boards',
                'lid' => 'new',
                'attributes' => ['name' => 'Fresh'],
                'relationships' => ['items' => ['data' => [['type' => 'notes', 'id' => '1']]]],
            ]],
            ['op' => 'update', 'ref' => ['type' => 'hooked-boards', 'lid' => 'new'], 'data' => [
                'type' => 'hooked-boards',
                'lid' => 'new',
                'relationships' => ['items' => ['data' => [['type' => 'notes', 'id' => '1'], ['type' => 'photos', 'id' => '2']]]],
            ]],
        ]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        $id = $response->json('atomic:results.0.data.id');
        self::assertIsString($id);
        self::assertSame(['notes:1' => [0, null], 'photos:2' => [1, null]], $this->rows($id));
        self::assertSame([
            [Mode::Replace, ['notes:1']],
            [Mode::Replace, ['notes:1', 'photos:2']],
        ], HookedBoardResource::$fills);
    }

    #[Test]
    public function anAtomicBatchUpdatesAParentsRowsThroughTheHook(): void
    {
        $response = $this->atomic([
            ['op' => 'update', 'ref' => ['type' => 'hooked-boards', 'id' => '2'], 'data' => [
                'type' => 'hooked-boards',
                'id' => '2',
                'relationships' => ['items' => ['data' => [['type' => 'photos', 'id' => '1']]]],
            ]],
            ['op' => 'add', 'ref' => ['type' => 'hooked-boards', 'id' => '2', 'relationship' => 'items'], 'data' => [['type' => 'notes', 'id' => '3']]],
        ]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());

        self::assertSame(['photos:1' => [0, null], 'notes:3' => [1, null]], $this->rows('2'));
        self::assertSame([
            [Mode::Replace, ['photos:1']],
            [Mode::Add, ['notes:3']],
        ], HookedBoardResource::$fills);
    }

    /**
     * @param list<array<string, mixed>> $operations
     *
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function atomic(array $operations): TestResponse
    {
        $ext = 'application/vnd.api+json; ext="https://jsonapi.org/ext/atomic"';

        return $this->call('POST', '/api/operations', [], [], [], ['HTTP_ACCEPT' => $ext, 'CONTENT_TYPE' => $ext], \json_encode(['atomic:operations' => $operations], \JSON_THROW_ON_ERROR));
    }

    /**
     * Board `$id`'s link rows read through the data layer, as `type:id` to position and label,
     * in position order.
     *
     * @return array<string, array{0: int, 1: string|null}>
     */
    private function rows(string $id): array
    {
        $providers = $this->app?->make(DataProviderRegistry::class);
        self::assertInstanceOf(DataProviderRegistry::class, $providers);
        $board = $providers->forType('hooked-boards')->fetchOne('hooked-boards', $id);
        self::assertNotNull($board);
        $held = Accessor::get($board, 'boardItems');
        self::assertIsIterable($held);

        $rows = [];
        foreach ($held as $row) {
            self::assertInstanceOf(BoardItem::class, $row);
            $rows[$row->item_type . ':' . $row->item_id] = [$row->position, $row->label];
        }
        \uasort($rows, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

        return $rows;
    }

    /**
     * @return list<string>
     */
    private function ids(string $uri): array
    {
        $data = $this->read($uri)->json('data');
        self::assertIsArray($data);

        return \array_values(\array_map(static fn(mixed $member): string => \is_array($member) && \is_string($member['id'] ?? null) ? $member['id'] : '', $data));
    }

    /**
     * @return list<string>
     */
    private function keys(mixed $data): array
    {
        self::assertIsArray($data);

        return \array_values(\array_map(static fn(mixed $member): string => \is_array($member) && \is_string($member['type'] ?? null) && \is_string($member['id'] ?? null) ? $member['type'] . ':' . $member['id'] : '', $data));
    }

    /**
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function read(string $uri): TestResponse
    {
        $response = $this->get($uri, ['Accept' => self::MEDIA_TYPE]);
        self::assertSame(200, $response->getStatusCode(), $uri . ': ' . $response->getContent());

        return $response;
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function write(string $method, string $uri, array $document): TestResponse
    {
        return $this->json($method, $uri, $document, ['Accept' => self::MEDIA_TYPE, 'CONTENT_TYPE' => self::MEDIA_TYPE]);
    }
}
