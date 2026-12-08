<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature\ComputedRelations;

use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\Tests\Fixtures\ComputedRelations\AccountResource;
use haddowg\JsonApiLaravel\Tests\Fixtures\ComputedRelations\ComputedRelationsServiceProvider;
use haddowg\JsonApiLaravel\Tests\Fixtures\ComputedRelations\ImportResource;
use haddowg\JsonApiLaravel\Tests\Fixtures\ComputedRelations\LedgerResource;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\Test;

/**
 * The documents a relation computed by an `extractUsing()` closure renders, and how often its
 * closure runs: once per parent the caller may read it on, whichever paths read it. Run against
 * both stores ({@see ComputedRelationsServiceProvider} has the seed).
 */
abstract class ComputedRelationsTestCase extends Orchestra
{
    private const string COUNTABLE = 'https://haddowg.github.io/json-api/profiles/countable/';

    private const string RELATIONSHIP_QUERIES = 'https://haddowg.github.io/json-api/profiles/relationship-queries/';

    /**
     * `eloquent` or `memory`.
     */
    abstract protected function store(): string;

    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        // Set here, since the fixture's provider registers before defineEnvironment() runs.
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $app['config'];
        $config->set('computed_relations.store', $this->store());

        return [JsonApiServiceProvider::class, ComputedRelationsServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();

        ImportResource::$calls = [];
        LedgerResource::$calls = [];
        AccountResource::$squadCalls = 0;
    }

    #[Test]
    public function aComputedToManyReadInItsOrderRunsItsClosureOncePerParent(): void
    {
        $response = $this->fetch('/api/imports?fields[imports]=sortedEntries');

        $response->assertOk();
        self::assertSame(['2', '1'], \array_column((array) $response->json('data.0.relationships.sortedEntries.data'), 'id'));
        self::assertSame(4, self::calls('sortedEntries'));
    }

    #[Test]
    public function withCountOfAComputedToManyReadInItsOrderReusesItsValues(): void
    {
        $response = $this->fetch('/api/imports?fields[imports]=sortedEntries&withCount=sortedEntries', self::COUNTABLE);

        $response->assertOk();
        self::assertSame([2, 1, 0, 1], [
            $response->json('data.0.relationships.sortedEntries.meta.total'),
            $response->json('data.1.relationships.sortedEntries.meta.total'),
            $response->json('data.2.relationships.sortedEntries.meta.total'),
            $response->json('data.3.relationships.sortedEntries.meta.total'),
        ]);
        self::assertSame(4, self::calls('sortedEntries'));
    }

    #[Test]
    public function theRelationshipQueriesWindowReadsAComputedToManyOncePerParent(): void
    {
        $response = $this->fetch('/api/imports?fields[imports]=sortedEntries&relatedQuery[sortedEntries][sort]=label', self::RELATIONSHIP_QUERIES);

        $response->assertOk();
        self::assertSame(['1', '2'], \array_column((array) $response->json('data.0.relationships.sortedEntries.data'), 'id'));
        self::assertSame(4, self::calls('sortedEntries'));
    }

    #[Test]
    public function aWindowSortAppliesToALazyComputedToManyThatRendersItsData(): void
    {
        $response = $this->fetch('/api/ledgers?relatedQuery[lines][sort]=-label', self::RELATIONSHIP_QUERIES);

        $response->assertOk();
        self::assertSame(['2', '1'], \array_column((array) $response->json('data.0.relationships.lines.data'), 'id'));
        // Eloquent windows a relation named after a model relation through that relation.
        self::assertLessThanOrEqual(4, LedgerResource::$calls['lines'] ?? 0);
    }

    #[Test]
    public function aWindowFilterAppliesToALazyComputedToManyThatRendersItsData(): void
    {
        $response = $this->fetch('/api/ledgers?relatedQuery[lines][filter][label]=b', self::RELATIONSHIP_QUERIES);

        $response->assertOk();
        self::assertSame(['2'], \array_column((array) $response->json('data.0.relationships.lines.data'), 'id'));
        self::assertSame([], $response->json('data.1.relationships.lines.data'));
    }

    #[Test]
    public function aWindowSortOrdersAPaginatedComputedToManyBeforeItsFirstPage(): void
    {
        $response = $this->fetch('/api/ledgers?relatedQuery[pagedLines][sort]=-label', self::RELATIONSHIP_QUERIES);

        $response->assertOk();
        self::assertSame(['2'], \array_column((array) $response->json('data.0.relationships.pagedLines.data'), 'id'));
        self::assertLessThanOrEqual(4, LedgerResource::$calls['pagedLines'] ?? 0);
    }

    #[Test]
    public function theRelatedEndpointOfAComputedToManySortsAndFilters(): void
    {
        $sorted = $this->fetch('/api/imports/1/entries?sort=-label');
        $sorted->assertOk();
        self::assertSame(['2', '1'], \array_column((array) $sorted->json('data'), 'id'));

        $filtered = $this->fetch('/api/imports/1/entries?filter[label]=a');
        $filtered->assertOk();
        self::assertSame(['1'], \array_column((array) $filtered->json('data'), 'id'));
    }

    #[Test]
    public function aComputedToOneRendersItsLinkageAndIdentifierMeta(): void
    {
        $response = $this->fetch('/api/imports?fields[imports]=creator');

        $response->assertOk();
        self::assertSame(['1', '2', '3', null], $this->linkageIds($response, 'creator'));
        self::assertSame('Ada', $response->json('data.0.relationships.creator.data.meta.name'));
        self::assertSame('Brian', $response->json('data.1.relationships.creator.data.meta.name'));
        self::assertArrayHasKey('data', (array) $response->json('data.3.relationships.creator'));
        self::assertSame(4, self::calls('creator'));
    }

    #[Test]
    public function aLinkageOnlyComputedRelationRendersItsLinkage(): void
    {
        $response = $this->fetch('/api/accounts');

        $response->assertOk();
        self::assertSame('1', $response->json('data.0.relationships.squad.data.id'));
        self::assertSame('2', $response->json('data.1.relationships.squad.data.id'));
        self::assertSame('1', $response->json('data.2.relationships.squad.data.id'));
        self::assertNull($response->json('data.3.relationships.squad.data'));
        self::assertSame(4, AccountResource::$squadCalls);
    }

    #[Test]
    public function aComputedToManyRendersItsMembers(): void
    {
        $response = $this->fetch('/api/imports?include=entries&fields[imports]=entries');

        $response->assertOk();
        self::assertSame(['1', '2'], \array_column((array) $response->json('data.0.relationships.entries.data'), 'id'));
        self::assertSame(['3'], \array_column((array) $response->json('data.1.relationships.entries.data'), 'id'));
        self::assertSame([], $response->json('data.2.relationships.entries.data'));
        self::assertSame(['4'], \array_column((array) $response->json('data.3.relationships.entries.data'), 'id'));
        self::assertSame(['1', '2', '3', '4'], $this->includedIds($response, 'entries'));
        self::assertSame(4, self::calls('entries'));
    }

    #[Test]
    public function nestedComputedIncludesRenderEveryLevel(): void
    {
        $response = $this->fetch('/api/imports?include=creator.squad&fields[imports]=creator');

        $response->assertOk();
        self::assertSame(['1', '2', '3'], $this->includedIds($response, 'accounts'));
        self::assertSame(['1', '2'], $this->includedIds($response, 'teams'));
        self::assertSame(4, self::calls('creator'));
        self::assertSame(3, AccountResource::$squadCalls);
    }

    #[Test]
    public function aComputedRelationToAScopedTypeIsNarrowedAndReadOncePerParent(): void
    {
        $linkage = $this->fetch('/api/imports?fields[imports]=auditor');

        $linkage->assertOk();
        self::assertSame(['3', null, '1', null], $this->linkageIds($linkage, 'auditor'));
        self::assertSame(4, self::calls('auditor'));

        ImportResource::$calls = [];
        $included = $this->fetch('/api/imports?include=auditor&fields[imports]=auditor');

        $included->assertOk();
        self::assertSame(['3', null, '1', null], $this->linkageIds($included, 'auditor'));
        self::assertSame(['1', '3'], $this->includedIds($included, 'auditors'));
        self::assertSame(4, self::calls('auditor'));
    }

    #[Test]
    public function withCountReusesTheValuesTheIncludeRead(): void
    {
        $response = $this->fetch('/api/imports?include=entries&fields[imports]=entries&withCount=entries', self::COUNTABLE);

        $response->assertOk();
        self::assertSame([2, 1, 0, 1], [
            $response->json('data.0.relationships.entries.meta.total'),
            $response->json('data.1.relationships.entries.meta.total'),
            $response->json('data.2.relationships.entries.meta.total'),
            $response->json('data.3.relationships.entries.meta.total'),
        ]);
        self::assertSame(4, self::calls('entries'));
    }

    #[Test]
    public function aWithheldComputedRelationRunsNoClosure(): void
    {
        $linkage = $this->fetch('/api/imports?fields[imports]=secret');

        $linkage->assertOk();
        self::assertSame('1', $linkage->json('data.0.relationships.secret.data.id'));
        self::assertArrayNotHasKey('data', (array) $linkage->json('data.1.relationships.secret'));
        self::assertSame(3, self::calls('secret'));

        ImportResource::$calls = [];
        $included = $this->fetch('/api/imports?include=secret&fields[imports]=secret');

        $included->assertOk();
        self::assertArrayNotHasKey('data', (array) $included->json('data.1.relationships.secret'));
        self::assertSame(['1', '3'], $this->includedIds($included, 'accounts'));
        self::assertSame(3, self::calls('secret'));
    }

    /**
     * How often the `imports` closure of `$relation` ran since the last reset.
     */
    protected static function calls(string $relation): int
    {
        return ImportResource::$calls[$relation] ?? 0;
    }

    /**
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    protected function fetch(string $uri, ?string $profile = null): TestResponse
    {
        $accept = $profile === null ? 'application/vnd.api+json' : 'application/vnd.api+json;profile="' . $profile . '"';

        return $this->get($uri, ['Accept' => $accept]);
    }

    /**
     * Each resource's linkage id for `$relation`, in document order.
     *
     * @param TestResponse<\Symfony\Component\HttpFoundation\Response> $response
     *
     * @return list<mixed>
     */
    protected function linkageIds(TestResponse $response, string $relation): array
    {
        $ids = [];
        foreach (\array_keys((array) $response->json('data')) as $index) {
            $ids[] = $response->json('data.' . $index . '.relationships.' . $relation . '.data.id');
        }

        return $ids;
    }

    /**
     * @param TestResponse<\Symfony\Component\HttpFoundation\Response> $response
     *
     * @return list<string>
     */
    protected function includedIds(TestResponse $response, string $type): array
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
