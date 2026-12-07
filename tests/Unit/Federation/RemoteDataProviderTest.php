<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Unit\Federation;

use haddowg\JsonApi\Collection\CursorCollectionResult;
use haddowg\JsonApi\Exception\AuthenticationRequired;
use haddowg\JsonApi\Exception\FilterParamUnrecognized;
use haddowg\JsonApi\Exception\RemoteContractMismatch;
use haddowg\JsonApi\Exception\RemoteUnavailable;
use haddowg\JsonApi\Exception\SortParamUnrecognized;
use haddowg\JsonApi\Operation\OperationHandlerInterface;
use haddowg\JsonApi\Operation\QueryParameters;
use haddowg\JsonApi\Operation\Target;
use haddowg\JsonApi\Pagination\CursorBoundary;
use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Pagination\CursorWindow;
use haddowg\JsonApi\Pagination\OffsetWindow;
use haddowg\JsonApi\Remote\FederationContext;
use haddowg\JsonApi\Remote\RemoteDocument;
use haddowg\JsonApi\Remote\RemoteRelation;
use haddowg\JsonApi\Remote\RemoteRequest;
use haddowg\JsonApi\Remote\RemoteResourceObject;
use haddowg\JsonApi\Remote\RemoteTransportInterface;
use haddowg\JsonApi\Remote\RemoteTypeDescriptor;
use haddowg\JsonApi\Request\JsonApiRequest;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\ForeignKey;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApiLaravel\DataProvider\CollectionCriteria;
use haddowg\JsonApiLaravel\DataProvider\ForeignKeyParents;
use haddowg\JsonApiLaravel\DataProvider\IncludeLevelRun;
use haddowg\JsonApiLaravel\DataProvider\RemoteDataProvider;
use haddowg\JsonApiLaravel\Federation\FederationContextHolder;
use haddowg\JsonApiLaravel\Federation\RemoteRelationGuard;
use haddowg\JsonApiLaravel\Federation\RemoteTypeRegistry;
use haddowg\JsonApiLaravel\Federation\StartsRemoteReadsInterface;
use haddowg\JsonApiLaravel\Operation\TargetResolver;
use haddowg\JsonApiLaravel\Server\ServerFactory;
use haddowg\JsonApiLaravel\Server\ServerRegistry;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

/**
 * The remote provider against a recording transport: `leads` is local on the `default`
 * server and relates to `campaigns`, which the owner `crm` serves and partitions by
 * `lead`.
 */
#[CoversClass(RemoteDataProvider::class)]
final class RemoteDataProviderTest extends TestCase
{
    private string $directory = '';

    private RecordingTransport $transport;

    private ?Request $current = null;

    private RemoteTypeRegistry $types;

    private ServerRegistry $servers;

    /** @var list<array{level: string, message: string}> */
    private array $logged = [];

    protected function setUp(): void
    {
        $this->directory = \sys_get_temp_dir() . '/remote-data-provider-' . \bin2hex(\random_bytes(4));
        \mkdir($this->directory);
        \file_put_contents($this->directory . '/campaigns.json', self::campaigns()->toJson());
        \file_put_contents($this->directory . '/organisations.json', (new RemoteTypeDescriptor('organisations', 'crm', idFilter: 'id', listFilters: ['id']))->toJson());

        $this->transport = new RecordingTransport();
        $this->reload();
    }

    /**
     * Reads the descriptors afresh, as a new process would.
     */
    private function reload(): void
    {
        $this->types = new RemoteTypeRegistry(['default' => [$this->directory . '/campaigns.json', $this->directory . '/organisations.json']], ['default', 'admin'], fn(): ?Request => $this->current);
        $this->servers = $this->servers();
    }

    protected function tearDown(): void
    {
        foreach (\glob($this->directory . '/*') ?: [] as $file) {
            \unlink($file);
        }
        \rmdir($this->directory);
    }

    #[Test]
    public function it_claims_the_remote_types_of_the_requests_server_only(): void
    {
        $provider = $this->provider();

        self::assertTrue($provider->supports('campaigns'), 'outside a request, a type no server owns');
        self::assertFalse($provider->supports('leads'));

        $admin = Request::create('/admin/things');
        $admin->setRouteResolver(static fn(): Route => (new Route('GET', '/admin/things', []))->defaults(TargetResolver::SERVER_ATTRIBUTE, 'admin')->defaults(TargetResolver::TYPE_ATTRIBUTE, 'things'));
        $this->current = $admin;
        self::assertFalse($provider->supports('campaigns'), 'admin registers no remote types');

        $scoped = $this->provider();
        $claimed = $this->types->on('default', static fn(): bool => $scoped->supports('campaigns'));
        self::assertTrue($claimed);
    }

    #[Test]
    public function aForeignKeyReadIsOnePartitionedReadKeyingEveryParent(): void
    {
        $this->transport->answer = static fn(RemoteRequest $request): array => [
            'data' => [self::campaign('c1'), self::campaign('c2')],
            'meta' => ['partitions' => [
                '1' => ['ids' => ['c1', 'c2'], 'page' => ['currentPage' => 1, 'perPage' => 2, 'total' => 3, 'lastPage' => 2]],
                '2' => ['ids' => ['c2'], 'page' => ['currentPage' => 1, 'perPage' => 2, 'total' => 1, 'lastPage' => 1]],
                '3' => ['ids' => [], 'page' => ['currentPage' => 1, 'perPage' => 2, 'total' => 0, 'lastPage' => 0]],
            ]],
        ];

        $batch = $this->provider()->fetchByForeignKey('campaigns', $this->relation('campaigns'), new ForeignKey('lead', 'lead'), $this->parents(['1', '2', '3', '4']), $this->criteria(new OffsetWindow(0, 2)), $this->request(['include' => 'campaigns']));

        self::assertCount(1, $this->transport->sent);
        self::assertSame('/campaigns?filter%5Blead%5D=1%2C2%2C3%2C4&page%5Bpartition%5D=lead&page%5Bnumber%5D=1&page%5Bsize%5D=2', $this->transport->sent[0]->uri());
        self::assertSame(['Authorization' => 'Bearer caller'], $this->transport->sent[0]->headers);
        self::assertSame('campaigns', $this->transport->sent[0]->includePath);

        self::assertSame(['c1', 'c2'], self::ids($batch->for('1')->items));
        self::assertSame(3, $batch->for('1')->total);
        self::assertTrue($batch->for('1')->hasMore);
        self::assertFalse($batch->for('2')->hasMore);
        self::assertTrue($batch->has('3'));
        self::assertTrue($batch->has('4'), 'a parent the owner answered nothing for is keyed too');
        self::assertSame([], self::ids($batch->for('4')->items));
    }

    #[Test]
    public function aForeignKeyCountIsOneIdOnlyPartitionedRead(): void
    {
        $this->transport->answer = static fn(RemoteRequest $request): array => [
            'data' => [['type' => 'campaigns', 'id' => 'c1']],
            'meta' => ['partitions' => [
                '1' => ['ids' => ['c1'], 'page' => ['currentPage' => 1, 'perPage' => 1, 'total' => 3, 'lastPage' => 3]],
                '2' => ['ids' => [], 'page' => ['currentPage' => 1, 'perPage' => 1, 'total' => 0, 'lastPage' => 0]],
            ]],
        ];

        $counts = $this->provider()->countByForeignKey('campaigns', $this->relation('campaigns'), new ForeignKey('lead', 'lead'), $this->parents(['1', '2']), $this->criteria(), $this->request());

        self::assertSame(['1' => 3, '2' => 0], $counts);
        self::assertCount(1, $this->transport->sent);
        self::assertSame('/campaigns?filter%5Blead%5D=1%2C2&page%5Bpartition%5D=lead&page%5Bnumber%5D=1&page%5Bsize%5D=1&fields%5Bcampaigns%5D=&withCount=_self_', $this->transport->sent[0]->uri());
    }

    #[Test]
    public function aForeignKeyReadWithoutAWindowIsRefusedRatherThanTruncated(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('would stop at its owner\'s default page size');

        try {
            $this->provider()->fetchByForeignKey('campaigns', $this->relation('campaigns'), new ForeignKey('lead', 'lead'), $this->parents(['1']), $this->criteria(), $this->request());
        } finally {
            self::assertSame([], $this->transport->sent);
        }
    }

    #[Test]
    public function aToManyIntoARemoteTypeWithoutAPaginatorFailsTheBuild(): void
    {
        self::assertSame([], RemoteRelationGuard::problems($this->servers->get('default'), 'default'));
        self::assertSame([], RemoteRelationGuard::problems($this->servers->get('admin'), 'admin'));

        self::assertSame(
            ['Relation "campaigns" on type "leads" (server "default") reads the remote type "campaigns" through a foreign key without a paginator. Its owner answers a page at a time, so give the relation or the server a paginator rather than read every member.'],
            RemoteRelationGuard::problems($this->servers(maxPerPage: 0)->get('default'), 'default'),
        );
    }

    #[Test]
    public function aCursorPagedToManyIntoATypeItsOwnerCannotPageByCursorFailsTheBuild(): void
    {
        $problems = RemoteRelationGuard::problems($this->servers(lead: CursorLeadResource::class)->get('default'), 'default');

        self::assertCount(1, $problems);
        self::assertStringContainsString('pages the remote type "campaigns" by cursor, which its owner doesn\'t offer', $problems[0]);
    }

    #[Test]
    public function idsAreSplitSoNoReadExceedsTheUrlLimit(): void
    {
        $ids = \array_map(static fn(int $id): string => 'campaign-' . $id, \range(1, 60));
        $this->transport->answer = static fn(RemoteRequest $request): array => ['data' => []];

        $this->provider(maxUrlLength: 256)->fetchMany('campaigns', $ids);

        self::assertGreaterThan(1, \count($this->transport->sent));
        $sent = [];
        foreach ($this->transport->sent as $request) {
            self::assertLessThanOrEqual(256, \strlen($request->uri()));
            \array_push($sent, ...\explode(',', $request->query['filter[id]'] ?? ''));
        }
        self::assertSame($ids, $sent);
    }

    #[Test]
    public function theUrlLimitCountsTheOwnersBaseUri(): void
    {
        $ids = \array_map(static fn(int $id): string => 'campaign-' . $id, \range(1, 30));
        $base = 'https://crm.internal/' . \str_repeat('x', 120);
        $this->transport->answer = static fn(RemoteRequest $request): array => ['data' => []];

        $this->provider(maxUrlLength: 256, baseUris: ['crm' => $base])->fetchMany('campaigns', $ids);

        self::assertGreaterThan(2, \count($this->transport->sent));
        foreach ($this->transport->sent as $request) {
            self::assertLessThanOrEqual(256, \strlen($base) + \strlen($request->uri()));
        }
    }

    #[Test]
    public function aReadGoesToTheOwnersOwnPathsInTheKeysOfTheStrategyThatPartitions(): void
    {
        \file_put_contents($this->directory . '/campaigns.json', (new RemoteTypeDescriptor(
            type: 'campaigns',
            owner: 'crm',
            idFilter: 'id',
            listFilters: ['id', 'lead'],
            partitions: ['lead'],
            paginator: ['strategy' => 'multi', 'default' => 'offset'],
            collectionPath: '/marketing/campaigns',
            resourcePath: '/marketing/campaigns/{id}',
            paginatorArms: [
                'offset' => ['strategy' => 'offset', 'keys' => ['offset' => 'offset', 'limit' => 'limit']],
                'page' => ['strategy' => 'page', 'keys' => ['number' => 'n', 'size' => 's'], 'partitions' => ['lead']],
                'cursor' => ['strategy' => 'cursor', 'keys' => ['size' => 'size', 'after' => 'after', 'before' => 'before'], 'partitions' => ['lead']],
            ],
        ))->toJson());
        $this->reload();
        $this->transport->answer = static fn(RemoteRequest $request): array => ['data' => [], 'meta' => ['partitions' => []]];
        $provider = $this->provider();

        $provider->fetchByForeignKey('campaigns', $this->relation('campaigns'), new ForeignKey('lead', 'lead'), $this->parents(['1']), $this->criteria(new OffsetWindow(10, 5)), $this->request());
        $provider->fetchByForeignKey('campaigns', $this->relation('campaigns'), new ForeignKey('lead', 'lead'), $this->parents(['1']), new CollectionCriteria(new QueryParameters(fields: [], includes: [], sort: [], filter: [], pagination: []), window: new CursorWindow(3)), $this->request());
        $provider->fetchOne('campaigns', 'c1');

        // The offset default doesn't partition by lead, so the page arm is selected by kind.
        self::assertSame('/marketing/campaigns?filter%5Blead%5D=1&page%5Bpartition%5D=lead&page%5Bn%5D=3&page%5Bs%5D=5&page%5Bkind%5D=page', $this->transport->sent[0]->uri());
        // A cursor page is the plain filtered read, whose links carry the owner's cursors.
        self::assertSame('/marketing/campaigns?filter%5Blead%5D=1&page%5Bsize%5D=3&page%5Bkind%5D=cursor', $this->transport->sent[1]->uri());
        self::assertSame('/marketing/campaigns/c1', $this->transport->sent[2]->uri());
    }

    #[Test]
    public function aLaterCursorPagePassesTheOwnersCursorOnAndLinksWithItsNext(): void
    {
        \file_put_contents($this->directory . '/campaigns.json', (new RemoteTypeDescriptor(
            type: 'campaigns',
            owner: 'crm',
            idFilter: 'id',
            listFilters: ['id', 'lead'],
            partitions: ['lead'],
            paginator: ['strategy' => 'cursor', 'keys' => ['after' => 'after', 'before' => 'before', 'size' => 'size'], 'partitions' => ['lead']],
        ))->toJson());
        $this->reload();
        $this->transport->answer = static fn(RemoteRequest $request): array => [
            'data' => [self::campaign('c3'), self::campaign('c4')],
            'links' => [
                'next' => ['href' => 'https://crm.internal/campaigns?filter%5Blead%5D=1&page%5Bafter%5D=OWNER-NEXT&page%5Bsize%5D=2'],
                'prev' => 'https://crm.internal/campaigns?filter%5Blead%5D=1&page%5Bbefore%5D=OWNER-PREV&page%5Bsize%5D=2',
            ],
        ];
        $request = new JsonApiRequest((new ServerRequest('GET', '/leads/1/campaigns'))
            ->withQueryParams(['page' => ['after' => 'OWNER-CURSOR', 'size' => '2']])
            ->withAttribute(TargetResolver::SERVER_ATTRIBUTE, 'default')
            ->withAttribute(Target::class, new Target('leads', '1', 'campaigns')));
        $window = new CursorWindow(2, new CursorBoundary(['id' => 'c2'], true));
        $criteria = new CollectionCriteria(new QueryParameters(fields: [], includes: [], sort: [], filter: [], pagination: []), window: $window);

        $page = $this->provider()->fetchByForeignKey('campaigns', $this->relation('campaigns'), new ForeignKey('lead', 'lead'), $this->parents(['1']), $criteria, $request)->for('1');

        self::assertSame('/campaigns?filter%5Blead%5D=1&page%5Bsize%5D=2&page%5Bafter%5D=OWNER-CURSOR', $this->transport->sent[0]->uri());
        self::assertInstanceOf(CursorCollectionResult::class, $page);
        self::assertSame(['c3', 'c4'], self::ids($page->items));
        self::assertSame('OWNER-NEXT', $page->cursorAfter);
        self::assertSame('OWNER-PREV', $page->cursorBefore);
        self::assertTrue($page->hasMore);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('can\'t be read for 2 parents at once');
        $this->provider()->fetchByForeignKey('campaigns', $this->relation('campaigns'), new ForeignKey('lead', 'lead'), $this->parents(['1', '2']), $criteria, $request);
    }

    #[Test]
    public function aCursorPageOfAnOwnerWithoutCursorsIsRefused(): void
    {
        $criteria = new CollectionCriteria(new QueryParameters(fields: [], includes: [], sort: [], filter: [], pagination: []), window: new CursorWindow(2));

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('offers no cursor pages');
        $this->provider()->fetchByForeignKey('campaigns', $this->relation('campaigns'), new ForeignKey('lead', 'lead'), $this->parents(['1']), $criteria, $this->request());
    }

    #[Test]
    public function theRelatedEndpointForwardsTheFilterAndSortTheDescriptorListsAndRefusesTheRest(): void
    {
        $this->transport->answer = static fn(RemoteRequest $request): array => ['data' => [], 'meta' => ['partitions' => []]];
        $related = fn(array $query): JsonApiRequestInterface => new JsonApiRequest((new ServerRequest('GET', '/leads/1/campaigns'))
            ->withQueryParams($query)
            ->withAttribute(TargetResolver::SERVER_ATTRIBUTE, 'default')
            ->withAttribute(Target::class, new Target('leads', '1', 'campaigns')));
        $read = fn(array $query): mixed => $this->provider()->fetchByForeignKey('campaigns', $this->relation('campaigns'), new ForeignKey('lead', 'lead'), $this->parents(['1']), $this->criteria(new OffsetWindow(0, 5)), $related($query));

        $read(['filter' => ['status' => ['live', 'draft']], 'sort' => '-name']);
        self::assertSame('live,draft', $this->transport->sent[0]->query['filter[status]'] ?? null);
        self::assertSame('-name', $this->transport->sent[0]->query['sort'] ?? null);

        foreach ([
            [['filter' => ['bogus' => '1']], FilterParamUnrecognized::class],
            [['filter' => ['lead' => '2']], FilterParamUnrecognized::class],
            [['sort' => 'bogus'], SortParamUnrecognized::class],
        ] as [$query, $refusal]) {
            try {
                $read($query);
                self::fail('Refused: ' . \json_encode($query));
            } catch (\Exception $exception) {
                self::assertInstanceOf($refusal, $exception);
            }
        }
        self::assertCount(1, $this->transport->sent);
    }

    #[Test]
    public function aResourceAnyAnswerHeldIsReadOnceARequest(): void
    {
        $this->transport->answer = static fn(RemoteRequest $request): array => [
            'data' => [self::campaign('c1')],
            'included' => [['type' => 'organisations', 'id' => 'o1', 'attributes' => ['name' => 'Acme']]],
        ];
        $provider = $this->provider();

        $provider->fetchMany('campaigns', ['c1']);
        $again = $provider->fetchMany('campaigns', ['c1']);
        $organisation = $provider->fetchMany('organisations', ['o1']);

        self::assertCount(1, $this->transport->sent);
        self::assertSame(['c1'], self::ids($again));
        self::assertSame(['name' => 'Acme'], $organisation[0]->attributes());

        $provider->forget();
        $provider->fetchMany('campaigns', ['c1']);
        self::assertCount(2, $this->transport->sent);
    }

    #[Test]
    public function aResourceReadWithANarrowerFieldsetIsReadAgain(): void
    {
        $this->transport->answer = static fn(RemoteRequest $request): array => ['data' => [self::campaign('c1')]];
        $provider = $this->provider();
        $narrow = $this->request(['include' => 'campaign', 'fields' => ['campaigns' => 'name']]);

        $provider->fetchRelatedCollectionBatch('leads', [new LeadModel('1', 'c1')], $this->relation('campaign'), $this->criteria(), $narrow);
        $provider->fetchRelatedCollectionBatch('leads', [new LeadModel('1', 'c1')], $this->relation('campaign'), $this->criteria(), $narrow);
        self::assertCount(1, $this->transport->sent, 'the same fieldset is answered from memory');
        self::assertSame('name', $this->transport->sent[0]->query['fields[campaigns]'] ?? null);

        $provider->fetchMany('campaigns', ['c1']);
        self::assertCount(2, $this->transport->sent, 'every field is more than the narrow read held');
        self::assertArrayNotHasKey('fields[campaigns]', $this->transport->sent[1]->query);

        $provider->fetchRelatedCollectionBatch('leads', [new LeadModel('1', 'c1')], $this->relation('campaign'), $this->criteria(), $narrow);
        self::assertCount(2, $this->transport->sent, 'a full read answers any narrower need');
    }

    #[Test]
    public function admittingIdsIsAnIdOnlyRead(): void
    {
        $this->transport->answer = static fn(RemoteRequest $request): array => ['data' => [['type' => 'campaigns', 'id' => 'c2']]];

        $admitted = $this->provider()->admitIds('campaigns', ['c1', 'c2']);

        self::assertSame(['c2'], $admitted);
        self::assertSame('/campaigns?filter%5Bid%5D=c1%2Cc2&fields%5Bcampaigns%5D=', $this->transport->sent[0]->uri());
    }

    #[Test]
    public function aStoredToOneRendersItsIdWithoutARead(): void
    {
        $batch = $this->provider()->fetchRelatedCollectionBatch('leads', [new LeadModel('1', 'c1'), new LeadModel('2', null)], $this->relation('campaign'), $this->criteria(), $this->request());

        self::assertSame([], $this->transport->sent);
        self::assertSame(['c1'], self::ids($batch->for('1')->items));
        self::assertTrue($batch->has('2'));
        self::assertSame([], self::ids($batch->for('2')->items));
    }

    #[Test]
    public function anIncludedToOneIsReadByIdWithItsPathPushedDown(): void
    {
        $this->transport->answer = static fn(RemoteRequest $request): array => ['data' => [self::campaign('c1')]];

        $batch = $this->provider()->fetchRelatedCollectionBatch('leads', [new LeadModel('1', 'c1'), new LeadModel('2', 'c1')], $this->relation('campaign'), $this->criteria(), $this->request(['include' => 'campaign.organisation']));

        self::assertSame('/campaigns?filter%5Bid%5D=c1&include=organisation', $this->transport->sent[0]->uri());
        self::assertSame('campaign', $this->transport->sent[0]->includePath);
        self::assertSame(['c1'], self::ids($batch->for('2')->items));
    }

    #[Test]
    public function fetchOneReadsTheResourceAndACollectionIsRefused(): void
    {
        $this->transport->answer = static fn(RemoteRequest $request): ?array => \str_ends_with($request->path, '/c1') ? ['data' => self::campaign('c1')] : null;
        $this->transport->status = static fn(RemoteRequest $request): int => \str_ends_with($request->path, '/c1') ? 200 : 404;
        $context = new FederationContextHolder();
        $context->set(FederationContext::of(['Authorization' => 'Bearer held']));
        $provider = $this->provider(context: $context);

        self::assertSame('c1', $provider->fetchOne('campaigns', 'c1')?->id());
        self::assertNull($provider->fetchOne('campaigns', 'c9'));
        self::assertSame('/campaigns/c1', $this->transport->sent[0]->uri());
        self::assertSame(['Authorization' => 'Bearer held'], $this->transport->sent[0]->headers);

        $this->expectException(\LogicException::class);
        $provider->fetchCollection('campaigns', $this->criteria());
    }

    #[Test]
    public function aRefusalOfARequestBuiltFromTheDescriptorIsLoggedAsAContractMismatch(): void
    {
        $this->transport->answer = static fn(RemoteRequest $request): array => ['errors' => [['status' => '400', 'code' => 'FILTER_PARAM_UNRECOGNIZED']]];
        $this->transport->status = static fn(RemoteRequest $request): int => 400;

        try {
            $this->provider()->fetchMany('campaigns', ['c1']);
            self::fail('A contract mismatch was expected.');
        } catch (RemoteContractMismatch $exception) {
            self::assertSame(502, $exception->getStatusCode());
        }

        self::assertSame('error', $this->logged[0]['level'] ?? null);
    }

    #[Test]
    public function anOwnerFailureIsUnavailableAndAnAuthenticationFailurePropagates(): void
    {
        $this->transport->status = static fn(RemoteRequest $request): int => 503;
        try {
            $this->provider()->fetchMany('campaigns', ['c1']);
            self::fail('The owner was unavailable.');
        } catch (RemoteUnavailable $exception) {
            self::assertSame(502, $exception->getStatusCode());
        }

        $this->transport->status = static fn(RemoteRequest $request): int => 401;
        $this->expectException(AuthenticationRequired::class);
        $this->provider()->fetchMany('campaigns', ['c2']);
    }

    #[Test]
    public function aReadInAnIncludeStepStartsWhenItIsQueuedAndIsFinishedWhenTheLevelSettles(): void
    {
        $transport = new StartingTransport(static fn(RemoteRequest $request): array => ['data' => [self::campaign('c1')]]);
        $provider = $this->provider(transport: $transport);
        /** @var IncludeLevelRun<string> $run */
        $run = new IncludeLevelRun();

        self::assertNull($run->start(static fn(): array => self::ids($provider->fetchMany('campaigns', ['c1'])), true));
        self::assertSame(['start /campaigns?filter[id]=c1', 'poll'], $transport->events, 'the read starts as it is queued');

        self::assertNull($run->start(static fn(): array => self::ids($provider->fetchMany('campaigns', ['c1'])), true));
        self::assertSame(['local'], $run->start(static fn(): array => ['local'], false));
        self::assertSame(['start /campaigns?filter[id]=c1', 'poll', 'poll', 'poll'], $transport->events, 'the same request is not started again, and each step polls');

        self::assertSame(['c1', 'c1'], $run->settle());
        self::assertSame(['start /campaigns?filter[id]=c1', 'poll', 'poll', 'poll', 'finish /campaigns?filter[id]=c1'], $transport->events);
        self::assertSame([], $transport->sent);
    }

    #[Test]
    public function aReadTheTransportCannotStartIsSentWhenTheLevelSettles(): void
    {
        $transport = new StartingTransport(static fn(RemoteRequest $request): array => ['data' => [self::campaign('c1')]], starts: false);
        $provider = $this->provider(transport: $transport);
        /** @var IncludeLevelRun<string> $run */
        $run = new IncludeLevelRun();

        $run->start(static fn(): array => self::ids($provider->fetchMany('campaigns', ['c1'])), true);

        self::assertSame(['c1'], $run->settle());
        self::assertSame([], $transport->events);
        self::assertSame(['/campaigns?filter[id]=c1'], \array_map(static fn(RemoteRequest $request): string => \urldecode($request->uri()), $transport->sent));
    }

    #[Test]
    public function aReadOutsideAnIncludeLevelIsSentAtOnce(): void
    {
        $transport = new StartingTransport(static fn(RemoteRequest $request): array => ['data' => [self::campaign('c1')]]);

        self::assertSame(['c1'], self::ids($this->provider(transport: $transport)->fetchMany('campaigns', ['c1'])));
        self::assertSame([], $transport->events);
        self::assertCount(1, $transport->sent);
    }

    /**
     * @param array<string, string> $baseUris
     */
    private function provider(int $maxUrlLength = RemoteDataProvider::DEFAULT_MAX_URL_LENGTH, ?FederationContextHolder $context = null, array $baseUris = [], ?RemoteTransportInterface $transport = null): RemoteDataProvider
    {
        $logged = &$this->logged;
        $logger = new class ($logged) extends AbstractLogger {
            /**
             * @param list<array{level: string, message: string}> $logged
             */
            public function __construct(private array &$logged) {}

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->logged[] = ['level' => \is_string($level) ? $level : '', 'message' => (string) $message];
            }
        };

        $transport ??= $this->transport;

        return new RemoteDataProvider($this->types, static fn(): RemoteTransportInterface => $transport, $context ?? new FederationContextHolder(), fn(): ServerRegistry => $this->servers, ['default', 'admin'], $logger, $maxUrlLength, ownerBaseUris: $baseUris);
    }

    /**
     * @param array<string, mixed> $query
     */
    private function request(array $query = []): JsonApiRequestInterface
    {
        return new JsonApiRequest((new ServerRequest('GET', '/leads', ['Authorization' => 'Bearer caller']))
            ->withQueryParams($query)
            ->withAttribute(TargetResolver::SERVER_ATTRIBUTE, 'default')
            ->withAttribute(Target::class, new Target('leads')));
    }

    private function criteria(?OffsetWindow $window = null): CollectionCriteria
    {
        return new CollectionCriteria(new QueryParameters(fields: [], includes: [], sort: [], filter: [], pagination: []), window: $window);
    }

    private function relation(string $name): RelationInterface
    {
        $relation = $this->servers->get('default')->resourceFor('leads')->relationNamed($name);
        self::assertNotNull($relation);

        return $relation;
    }

    /**
     * @param list<string> $ids
     */
    private function parents(array $ids): ForeignKeyParents
    {
        $parents = [];
        foreach ($ids as $id) {
            $parents[$id] = new LeadModel($id, null);
        }

        return new ForeignKeyParents('leads', $parents, \array_combine($ids, $ids));
    }

    /**
     * @param class-string<AbstractResource> $lead
     */
    private function servers(int $maxPerPage = 100, string $lead = LeadResource::class): ServerRegistry
    {
        $psr17 = new Psr17Factory();
        $handler = $this->createStub(OperationHandlerInterface::class);
        $resolver = static fn(string $class): object => new $class();

        return new ServerRegistry([
            'default' => new ServerFactory($psr17, $psr17, $handler, $resolver, [$lead], maxPerPage: $maxPerPage, remoteTypes: \array_values($this->types->descriptors('default'))),
            'admin' => new ServerFactory($psr17, $psr17, $handler, $resolver, [], serverName: 'admin'),
        ]);
    }

    private static function campaigns(): RemoteTypeDescriptor
    {
        return new RemoteTypeDescriptor(
            type: 'campaigns',
            owner: 'crm',
            relations: [new RemoteRelation('organisation', false, ['organisations'], true, ['organisations'])],
            idFilter: 'id',
            listFilters: ['id', 'lead'],
            partitions: ['lead'],
            paginator: ['strategy' => 'page', 'keys' => ['number' => 'number', 'size' => 'size']],
            filters: ['id', 'lead', 'status'],
            sorts: ['name'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function campaign(string $id): array
    {
        return ['type' => 'campaigns', 'id' => $id, 'attributes' => ['name' => 'Campaign ' . $id]];
    }

    /**
     * @param iterable<mixed> $items
     *
     * @return list<string>
     */
    private static function ids(iterable $items): array
    {
        $ids = [];
        foreach ($items as $item) {
            if ($item instanceof RemoteResourceObject) {
                $ids[] = $item->id();
            }
        }

        return $ids;
    }
}

final class RecordingTransport implements RemoteTransportInterface
{
    /** @var list<RemoteRequest> */
    public array $sent = [];

    /** @var \Closure(RemoteRequest): ?array<string, mixed> */
    public \Closure $answer;

    /** @var \Closure(RemoteRequest): int */
    public \Closure $status;

    public function __construct()
    {
        $this->answer = static fn(RemoteRequest $request): ?array => null;
        $this->status = static fn(RemoteRequest $request): int => 200;
    }

    public function send(array $requests): array
    {
        $documents = [];
        foreach ($requests as $request) {
            $this->sent[] = $request;
            $documents[] = new RemoteDocument($request, ($this->status)($request), ($this->answer)($request));
        }

        return $documents;
    }
}

/**
 * Starts every read it can when it is queued, answers it when it is finished, and records
 * each start, poll and finish. A read it doesn't start is sent.
 */
final class StartingTransport implements StartsRemoteReadsInterface
{
    /** @var list<string> */
    public array $events = [];

    /** @var list<RemoteRequest> */
    public array $sent = [];

    /**
     * @param \Closure(RemoteRequest): ?array<string, mixed> $answer
     */
    public function __construct(private readonly \Closure $answer, private readonly bool $starts = true) {}

    public function send(array $requests): array
    {
        $documents = [];
        foreach ($requests as $request) {
            $this->sent[] = $request;
            $documents[] = new RemoteDocument($request, 200, ($this->answer)($request));
        }

        return $documents;
    }

    public function start(RemoteRequest $request): ?object
    {
        if (!$this->starts) {
            return null;
        }
        $this->events[] = 'start ' . \urldecode($request->uri());

        return $request;
    }

    public function poll(): void
    {
        $this->events[] = 'poll';
    }

    public function finish(array $started): array
    {
        $documents = [];
        foreach ($started as $request) {
            \assert($request instanceof RemoteRequest);
            $this->events[] = 'finish ' . \urldecode($request->uri());
            $documents[] = new RemoteDocument($request, 200, ($this->answer)($request));
        }

        return $documents;
    }
}

final class LeadModel
{
    public function __construct(
        public string $id,
        private ?string $campaignId,
    ) {}

    public function getCampaign(): ?RemoteResourceObject
    {
        return $this->campaignId === null ? null : RemoteResourceObject::identifier('campaigns', $this->campaignId);
    }
}

final class LeadResource extends AbstractResource
{
    public static string $type = 'leads';

    public function fields(): array
    {
        return [
            Id::make(),
            HasMany::make('campaigns', 'campaigns', 'lead')->readOnly(),
            BelongsTo::make('campaign', 'campaigns')->readOnly(),
        ];
    }
}

final class CursorLeadResource extends AbstractResource
{
    public static string $type = 'leads';

    public function fields(): array
    {
        return [
            Id::make(),
            HasMany::make('campaigns', 'campaigns', 'lead')->readOnly()->paginate(CursorPaginator::make()),
        ];
    }
}
