<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature\IdentifiedMorphMany;

use haddowg\JsonApi\Schema\Profile\CountableProfile;
use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\OpenApi\DocumentFactory;
use haddowg\JsonApiLaravel\Server\ServableResourceWarmer;
use haddowg\JsonApiLaravel\Tests\Fixtures\IdentifiedMorphMany\IdentifiedMorphManyServiceProvider;
use haddowg\JsonApiLaravel\Tests\Fixtures\IdentifiedMorphMany\OptionCatalog;
use haddowg\JsonApiLaravel\Tests\Support\RenderedLinkageAssertions;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\Test;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * A `MorphToMany` identified by join rows: `users` hold companies across agencies, advertisers
 * and publishers. The hiding variants hide agency 2, by a global scope or a scoping provider, so
 * every read leaves it out before any page or count. See {@see IdentifiedMorphManyServiceProvider}
 * for the seed.
 *
 * The documents under `tests/Fixtures/IdentifiedMorphMany/documents` are the exact response
 * bodies the Symfony bundle's twin suite renders, byte for byte; `composer byte-compat` checks
 * the two copies match when it finds a bundle checkout. Set `UPDATE_MTM_DOCUMENTS=1` to rewrite them, and read the diff.
 *
 * @internal
 */
abstract class IdentifiedMorphToManyTestCase extends Orchestra
{
    use RenderedLinkageAssertions;

    public const string MEDIA_TYPE = 'application/vnd.api+json';

    public const string COUNTS_ACCEPT = 'application/vnd.api+json;profile="' . CountableProfile::URI . '"';

    /**
     * Each shared document: its request, the `Accept` it sends and its status.
     *
     * @var array<string, array{0: string, 1: ?string, 2: int}>
     */
    public const array DOCUMENTS = [
        'collection' => ['/users', null, 200],
        'include' => ['/users/1?include=companies', null, 200],
        'sparse-include' => ['/users/1?include=companies&fields[users]=companies&fields[agencies]=name', null, 200],
        'with-count' => ['/users?withCount=companies', self::COUNTS_ACCEPT, 200],
        'related' => ['/users/1/companies', null, 200],
        'related-page' => ['/users/1/companies?page[number]=2&page[size]=2&withCount=_self_', self::COUNTS_ACCEPT, 200],
        'related-sparse' => ['/users/1/companies?fields[advertisers]=code', null, 200],
        'relationship' => ['/users/1/relationships/companies', null, 200],
        'relationship-page' => ['/users/1/relationships/companies?page[number]=2&page[size]=2&withCount=_self_', self::COUNTS_ACCEPT, 200],
        'relationship-sort' => ['/users/1/relationships/companies?sort=name', null, 400],
        'related-sort' => ['/users/1/companies?sort=name', null, 400],
        'related-filter' => ['/users/1/companies?filter[name]=Agency', null, 400],
        'queried-parent' => ['/targets/1', null, 200],
        'queried-with-count' => ['/targets/1?withCount=options', self::COUNTS_ACCEPT, 200],
        'queried-include' => ['/targets/1?include=options', null, 400],
        'queried-relationship' => ['/targets/1/relationships/options', null, 200],
        'queried-relationship-query' => ['/targets/1/relationships/options?filter[search]=north&filter[advertiser]=42&sort=-label&page[number]=1&page[size]=1&withCount=_self_', self::COUNTS_ACCEPT, 200],
        'queried-relationship-filter' => ['/targets/1/relationships/options?filter[name]=North', null, 400],
        'queried-relationship-sort' => ['/targets/1/relationships/options?sort=name', null, 400],
        'queried-related' => ['/targets/1/options', null, 404],
    ];

    /**
     * The refusal of a queried relation paged by cursor, word for word the bundle's.
     */
    private const string CURSOR_REFUSAL = 'MorphToMany relation "options" declares queriedBy() and is paged by a cursor paginator, but its closure only ever receives an offset window. Give the relation an offset paginator with paginate(), such as PagePaginator or OffsetPaginator.';

    private const array USER_ONE = ['agencies:1', 'advertisers:1', 'publishers:1', 'agencies:2', 'advertisers:2', 'agencies:3'];

    /**
     * `eloquent` or `memory`.
     */
    abstract protected function store(): string;

    /**
     * Whether agency 2 is hidden.
     */
    abstract protected function hides(): bool;

    /**
     * @return list<string> the user's stored companies as `type:id`, in stored order
     */
    abstract protected function storedCompanies(int $user): array;

    /**
     * Stores a join row naming `$type` for user `$user`.
     */
    abstract protected function storeCompany(int $user, string $type, int $id): void;

    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $app['config'];
        $config->set('mtm.store', $this->store());
        $config->set('mtm.hides', $this->hides());
        // The bundle's twin serves the API at the root of https://example.test.
        $config->set('jsonapi.base_uri', 'https://example.test');
        $config->set('jsonapi.servers.default.prefix', '');

        return [JsonApiServiceProvider::class, IdentifiedMorphManyServiceProvider::class];
    }

    #[Test]
    public function theBuildCheckAcceptsCandidatesThatDoNotOverrideGetType(): void
    {
        $warmer = $this->app?->make(ServableResourceWarmer::class);
        self::assertInstanceOf(ServableResourceWarmer::class, $warmer);

        // No candidate overrides getType(): the stored pairs name each member's type.
        self::assertSame([], \array_values(\array_filter($warmer->warm(), static fn(string $problem): bool => \str_contains($problem, 'getType'))));
    }

    #[Test]
    public function everyResponseIsItsSharedDocument(): void
    {
        foreach (self::DOCUMENTS as $name => [$path, $accept, $status]) {
            $response = $this->get($path, ['Accept' => $accept ?? self::MEDIA_TYPE]);
            self::assertSame($status, $response->getStatusCode(), $path . ': ' . $response->getContent());

            $file = \dirname(__DIR__, 2) . '/Fixtures/IdentifiedMorphMany/documents/' . ($this->hides() ? 'hidden' : 'plain') . '/' . $name . '.json';
            if (\getenv('UPDATE_MTM_DOCUMENTS') === '1') {
                if (!\is_dir(\dirname($file))) {
                    \mkdir(\dirname($file), 0o777, true);
                }
                \file_put_contents($file, (string) $response->getContent());
            }

            self::assertFileExists($file);
            self::assertSame(\file_get_contents($file), $response->getContent(), $path);
        }
    }

    #[Test]
    public function everyRelationshipTheDocumentRequiresDataOfCarriesIt(): void
    {
        $required = $this->requiredLinkage();
        // The bundle's twin requires the same of `users`, beside the types only it serves.
        self::assertSame(['users' => ['companies']], $required);

        foreach (['/users', '/users?include=companies'] as $path) {
            $this->assertRequiredLinkageRenders($required, $this->read($path)->json(), $path);
        }
    }

    #[Test]
    public function theLinkageKeepsPairOrderAndDropsOnlyAHiddenMember(): void
    {
        self::assertSame($this->visible(self::USER_ONE), $this->keys($this->read('/users/1')->json('data.relationships.companies.data')));
    }

    #[Test]
    public function theRelatedEndpointPagesInPairOrderWithExactTotals(): void
    {
        $visible = $this->visible(self::USER_ONE);
        $total = \count($visible);

        foreach ([1, 2, 3] as $number) {
            $document = $this->read('/users/1/companies?withCount=_self_&page[size]=2&page[number]=' . $number, self::COUNTS_ACCEPT);
            self::assertSame(\array_slice($visible, ($number - 1) * 2, 2), $this->keys($document->json('data')), 'page ' . $number);
            self::assertSame($total, $document->json('meta.total'));
            self::assertSame($total, $document->json('meta.page.total'));
        }
    }

    #[Test]
    public function withCountCountsTheAdmittedPairsOnOneParent(): void
    {
        $document = $this->read('/users/1?withCount=companies', self::COUNTS_ACCEPT);

        self::assertSame(\count($this->visible(self::USER_ONE)), $document->json('data.relationships.companies.meta.total'));
    }

    #[Test]
    public function anIncludeRendersEachAdmittedMemberOnce(): void
    {
        $document = $this->read('/users?include=companies');

        self::assertSame($this->visible(self::USER_ONE), $this->keys($document->json('included')));
    }

    #[Test]
    public function theRelationshipEndpointPagesInPairOrderWithExactTotals(): void
    {
        $visible = $this->visible(self::USER_ONE);

        foreach ([1, 2, 3] as $number) {
            $document = $this->read('/users/1/relationships/companies?withCount=_self_&page[size]=2&page[number]=' . $number, self::COUNTS_ACCEPT);
            self::assertSame(\array_slice($visible, ($number - 1) * 2, 2), $this->keys($document->json('data')), 'page ' . $number);
            self::assertSame($number < 3, $document->json('links.next') !== null, 'page ' . $number);
        }
    }

    #[Test]
    public function aCountFreeRelationshipPageKnowsWhetherMoreFollow(): void
    {
        self::assertNull($this->read('/users/1/relationships/companies?page[size]=2&page[number]=3')->json('links.next'));
        self::assertNotNull($this->read('/users/1/relationships/companies?page[size]=2&page[number]=1')->json('links.next'));
    }

    #[Test]
    public function theRelationshipEndpointRefusesAFilter(): void
    {
        $this->get('/users/1/relationships/companies?filter[name]=Agency', ['Accept' => self::MEDIA_TYPE])->assertStatus(400);
    }

    #[Test]
    public function theProjectedRelationshipEndpointTakesTheRelatedEndpointsPageParameters(): void
    {
        $factory = $this->app?->make(DocumentFactory::class);
        self::assertInstanceOf(DocumentFactory::class, $factory);
        $document = \json_decode((string) \json_encode($factory->forServer()->toArray()), true);
        $names = static fn(mixed $parameters): array => \array_map(
            static fn(mixed $parameter): mixed => \is_array($parameter) ? $parameter['name'] ?? null : null,
            \is_array($parameters) ? $parameters : [],
        );

        $relationship = $names($this->dig($document, 'paths', '/users/{id}/relationships/companies', 'get', 'parameters'));
        $related = $names($this->dig($document, 'paths', '/users/{id}/companies', 'get', 'parameters'));
        self::assertSame(['page', 'withCount'], $relationship);
        self::assertSame(\array_values(\array_intersect($related, ['page', 'withCount'])), $relationship);
    }

    #[Test]
    public function anUndeclaredStoredTypeIsAServerError(): void
    {
        $this->storeCompany(2, 'regions', 1);

        $this->get('/users/2', ['Accept' => self::MEDIA_TYPE])->assertStatus(500);
    }

    #[Test]
    public function aReplaceWritesThroughTheHookAndKeepsAHiddenMember(): void
    {
        $this->patchJson('/users/1/relationships/companies', ['data' => [
            ['type' => 'publishers', 'id' => '1'],
            ['type' => 'agencies', 'id' => '1'],
        ]], ['Accept' => self::MEDIA_TYPE, 'Content-Type' => self::MEDIA_TYPE])->assertOk();

        $stored = $this->hides() ? ['agencies:1', 'publishers:1', 'agencies:2'] : ['agencies:1', 'publishers:1'];
        self::assertSame($stored, $this->storedCompanies(1));
        self::assertSame(['agencies:1', 'publishers:1'], $this->keys($this->read('/users/1/relationships/companies')->json('data')));
    }

    #[Test]
    public function aFixedMembershipComparesTheStoredPairsAndKeepsAHiddenMember(): void
    {
        config(['mtm.fixed' => true]);
        $headers = ['Accept' => self::MEDIA_TYPE, 'Content-Type' => self::MEDIA_TYPE];
        $reordered = \array_map(static function (string $key): array {
            [$type, $id] = \explode(':', $key);

            return ['type' => $type, 'id' => $id];
        }, \array_reverse($this->visible(self::USER_ONE)));

        $this->patchJson('/users/1/relationships/companies', ['data' => $reordered], $headers)->assertOk();

        $changed = $this->patchJson('/users/1/relationships/companies', ['data' => \array_slice($reordered, 1)], $headers);
        $changed->assertStatus(403);
        self::assertSame('MEMBERSHIP_CHANGE_PROHIBITED', $changed->json('errors.0.code'));
        self::assertSame('/data/relationships/companies', $changed->json('errors.0.source.pointer'));
    }

    #[Test]
    public function anAddWritesThroughTheHook(): void
    {
        $this->postJson('/users/3/relationships/companies', ['data' => [
            ['type' => 'advertisers', 'id' => '1'],
        ]], ['Accept' => self::MEDIA_TYPE, 'Content-Type' => self::MEDIA_TYPE])->assertOk();

        self::assertSame(['agencies:1', 'publishers:1', 'advertisers:1'], $this->storedCompanies(3));
        self::assertSame(['agencies:1', 'publishers:1', 'advertisers:1'], $this->keys($this->read('/users/3/companies')->json('data')));
    }

    #[Test]
    public function aQueriedRelationRendersOnlyLinksOnItsParentAndNeverRunsTheClosure(): void
    {
        OptionCatalog::reset();

        foreach (['/targets' => 'data.0', '/targets/1' => 'data'] as $path => $at) {
            $parent = $this->read($path)->json($at);
            self::assertIsArray($parent);
            self::assertIsString($parent['id'] ?? null);
            self::assertSame(['links' => ['self' => ['href' => 'https://example.test/targets/' . $parent['id'] . '/relationships/options']]], $this->dig($parent, 'relationships', 'options'), $path);
        }
        self::assertSame(0, OptionCatalog::$queries);
    }

    #[Test]
    public function warmUpReportsNoInMemoryQueryForAQueriedRelation(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<string> */
            public array $notices = [];

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->notices[] = (string) $message;
            }
        };
        $this->app?->instance(LoggerInterface::class, $logger);
        $warmer = $this->app?->make(ServableResourceWarmer::class);
        self::assertInstanceOf(ServableResourceWarmer::class, $warmer);
        $warmer->warm();

        self::assertNotSame([], $logger->notices);
        foreach ($logger->notices as $notice) {
            self::assertStringNotContainsString('"options"', $notice);
        }
    }

    #[Test]
    public function itsOwnCursorPaginatorFailsWarmUp(): void
    {
        config(['mtm.cursor' => true]);
        $warmer = $this->app?->make(ServableResourceWarmer::class);
        self::assertInstanceOf(ServableResourceWarmer::class, $warmer);

        // The relation fails as it builds, as it does in the bundle.
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage(self::CURSOR_REFUSAL);
        $warmer->warm();
    }

    #[Test]
    public function anOffsetPagedQueriedRelationWarmsUpClean(): void
    {
        $warmer = $this->app?->make(ServableResourceWarmer::class);
        self::assertInstanceOf(ServableResourceWarmer::class, $warmer);

        self::assertSame([], \array_values(\array_filter($warmer->warm(), static fn(string $problem): bool => \str_contains($problem, '"targets"'))));
    }

    #[Test]
    public function aQueriedRelationshipEndpointPagesThroughTheClosure(): void
    {
        OptionCatalog::reset();

        $all = ['agencies:1', 'agencies:3', 'publishers:1', 'advertisers:2', 'advertisers:1'];
        foreach ([1, 2, 3] as $number) {
            $document = $this->read('/targets/1/relationships/options?withCount=_self_&page[size]=2&page[number]=' . $number, self::COUNTS_ACCEPT);
            self::assertSame(\array_slice($all, ($number - 1) * 2, 2), $this->keys($document->json('data')), 'page ' . $number);
            self::assertSame(5, $document->json('meta.total'));
        }
        self::assertSame(3, OptionCatalog::$queries);

        $filtered = $this->read('/targets/1/relationships/options?filter[search]=north&filter[advertiser]=42');
        self::assertSame(['advertisers:2', 'advertisers:1'], $this->keys($filtered->json('data')));
        self::assertSame(['label' => 'Northern Lights'], $filtered->json('data.0.meta.pivot'));
    }

    #[Test]
    public function aQueriedRelationsRelatedEndpointPagesThroughTheClosureAndLoadsThePage(): void
    {
        OptionCatalog::reset();

        $document = $this->read('/targets/1/reachableOptions?filter[advertiser]=42&sort=-label&page[size]=2');

        self::assertSame(['advertisers:1', 'advertisers:2'], $this->keys($document->json('data')));
        self::assertSame(['Advertiser One', 'Advertiser Two'], [$document->json('data.0.attributes.name'), $document->json('data.1.attributes.name')]);
        self::assertSame(1, OptionCatalog::$queries);
    }

    #[Test]
    public function aQueriedRelationsWriteRunsFillUsingAndRendersTheLinkageThroughTheClosure(): void
    {
        OptionCatalog::reset();

        $response = $this->patchJson('/targets/3/relationships/options', ['data' => [
            ['type' => 'publishers', 'id' => '1'],
            ['type' => 'agencies', 'id' => '1'],
        ]], ['Accept' => self::MEDIA_TYPE, 'Content-Type' => self::MEDIA_TYPE]);
        $response->assertOk();

        self::assertSame([['publishers:1', 'agencies:1']], OptionCatalog::$writes);
        self::assertSame(['agencies:1', 'agencies:3', 'publishers:1', 'advertisers:2', 'advertisers:1'], $this->keys($response->json('data')));
    }

    #[Test]
    public function aQueriedRelationsProjectedEndpointTakesItsFiltersSortsAndPage(): void
    {
        $factory = $this->app?->make(DocumentFactory::class);
        self::assertInstanceOf(DocumentFactory::class, $factory);
        $document = \json_decode((string) \json_encode($factory->forServer()->toArray()), true);

        $parameters = $this->dig($document, 'paths', '/targets/{id}/relationships/options', 'get', 'parameters');
        $names = \array_map(
            static fn(mixed $parameter): mixed => \is_array($parameter) ? $parameter['name'] ?? null : null,
            \is_array($parameters) ? $parameters : [],
        );
        self::assertSame(['filter[search]', 'filter[advertiser]', 'sort', 'page', 'withCount'], $names);
        self::assertNull($this->dig($document, 'paths', '/targets/{id}/options'));
        self::assertNull($this->dig($document, 'components', 'schemas', 'TargetsOptionsRelationship', 'examples'));
    }

    /**
     * @param list<string> $keys
     *
     * @return list<string>
     */
    protected function visible(array $keys): array
    {
        return $this->hides() ? \array_values(\array_diff($keys, ['agencies:2'])) : $keys;
    }

    /**
     * @return TestResponse<Response>
     */
    protected function read(string $path, ?string $accept = null): TestResponse
    {
        $response = $this->get($path, ['Accept' => $accept ?? self::MEDIA_TYPE]);
        self::assertSame(200, $response->getStatusCode(), $path . ': ' . $response->getContent());

        return $response;
    }

    private function dig(mixed $value, string ...$keys): mixed
    {
        foreach ($keys as $key) {
            $value = \is_array($value) ? $value[$key] ?? null : null;
        }

        return $value;
    }

    /**
     * @return list<string>
     */
    protected function keys(mixed $data): array
    {
        self::assertIsArray($data);

        $keys = [];
        foreach ($data as $member) {
            self::assertIsArray($member);
            self::assertIsString($member['type'] ?? null);
            self::assertIsString($member['id'] ?? null);
            $keys[] = $member['type'] . ':' . $member['id'];
        }

        return $keys;
    }
}
