<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use haddowg\JsonApi\Atomic\AtomicExtension;
use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\OpenApi\DocumentFactory;
use haddowg\JsonApiLaravel\Tests\Fixtures\AtomicRefusal\AtomicRefusalServiceProvider;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * The JSON:API **Atomic Operations** acceptance suite, asserted
 * byte-identical over HTTP on the in-memory witness ({@see InMemoryAtomicConformanceTest})
 * and the reference Eloquent provider ({@see EloquentAtomicConformanceTest}) over a matching
 * baseline (artists 1/2, album 1). The whole loop — parse, ext negotiation, in-order
 * execution, local-id resolution, all-or-nothing commit/rollback, pointer-prefixed errors —
 * is provider-agnostic (core owns it; the package supplies the transactional backend), so
 * the in-memory witness is the ground truth the Eloquent savepoint-nesting must match.
 *
 * The batch endpoint is opt-in: this suite enables it via {@see defineEnvironment()};
 * {@see \haddowg\JsonApiLaravel\Tests\Feature\AtomicDisabledTest} asserts the disabled 404.
 */
abstract class AtomicConformanceTestCase extends Orchestra
{
    public const string MEDIA_TYPE = 'application/vnd.api+json';

    public const string ATOMIC_MEDIA_TYPE = 'application/vnd.api+json; ext="' . AtomicExtension::URI . '"';

    /**
     * The workbench service provider that wires exactly ONE provider/persister pair
     * (in-memory or Eloquent) over the writable surface resources.
     *
     * @return class-string
     */
    abstract protected function conformanceServiceProvider(): string;

    /**
     * The provider adding the types a batch refuses, on the same data layer.
     *
     * @return class-string
     */
    protected function refusalServiceProvider(): string
    {
        return AtomicRefusalServiceProvider::class;
    }

    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            JsonApiServiceProvider::class,
            $this->conformanceServiceProvider(),
            $this->refusalServiceProvider(),
        ];
    }

    /**
     * @param \Illuminate\Foundation\Application $app
     */
    protected function defineEnvironment($app): void
    {
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $app['config'];
        $config->set('jsonapi.atomic_operations.enabled', true);
    }

    /**
     * Seeds the concrete's data layer. The in-memory concrete no-ops (the surface provider
     * seeds); the Eloquent concrete migrates + seeds a matching baseline.
     */
    protected function seedConformanceData(): void {}

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedConformanceData();
    }

    #[Test]
    #[Group('spec:atomic')]
    public function aLocalIdBatchCreatesAndCrossReferencesInOrder(): void
    {
        // op0 creates an artist under a local id; op1 creates an album that references that
        // artist by `lid` — resolved to the just-assigned id by the shared registry.
        $response = $this->atomic([
            ['op' => 'add', 'data' => ['type' => 'artists', 'lid' => 'new-artist', 'attributes' => ['name' => 'Aphex Twin', 'slug' => 'aphex-twin']]],
            ['op' => 'add', 'data' => [
                'type' => 'albums',
                'attributes' => ['title' => 'Selected Ambient Works', 'status' => 'released', 'releasedAt' => '1992-11-09T00:00:00+00:00'],
                'relationships' => ['artist' => ['data' => ['type' => 'artists', 'lid' => 'new-artist']]],
            ]],
        ]);

        $response
            ->assertOk()
            ->assertJsonCount(2, 'atomic:results')
            ->assertJsonPath('atomic:results.0.data.type', 'artists')
            ->assertJsonPath('atomic:results.0.data.attributes.name', 'Aphex Twin')
            ->assertJsonPath('atomic:results.1.data.type', 'albums')
            ->assertJsonPath('atomic:results.1.data.attributes.title', 'Selected Ambient Works');

        $artistId = $response->json('atomic:results.0.data.id');
        $albumId = $response->json('atomic:results.1.data.id');
        $this->assertIsString($artistId);
        $this->assertIsString($albumId);

        // The batch committed: a follow-up read sees the created album linked to the created
        // artist (the lid resolved to the real, durable id) — identical on both providers.
        $this->readJsonApi('/api/albums/' . $albumId)
            ->assertOk()
            ->assertJsonPath('data.relationships.artist.data.id', $artistId);
    }

    /**
     * @param array<string, mixed> $refused
     */
    #[Test]
    #[Group('spec:atomic')]
    #[TestWith(['not transactional', ['op' => 'add', 'data' => ['type' => 'ledgers', 'attributes' => ['name' => 'entry']]]], 'add of a type whose persister is not transactional')]
    #[TestWith(['not transactional', ['op' => 'update', 'ref' => ['type' => 'ledgers', 'id' => '1'], 'data' => ['type' => 'ledgers', 'id' => '1', 'attributes' => ['name' => 'Renamed']]]], 'update of a type whose persister is not transactional')]
    #[TestWith(['not transactional', ['op' => 'update', 'ref' => ['type' => 'ledgers', 'id' => '1', 'relationship' => 'artist'], 'data' => null]], 'relationship update of a type whose persister is not transactional')]
    #[TestWith(['atomic: false', ['op' => 'add', 'data' => ['type' => 'drafts', 'attributes' => ['title' => 'Kept apart']]]], 'add of a type declared atomic: false')]
    #[TestWith(['atomic: false', ['op' => 'remove', 'ref' => ['type' => 'drafts', 'id' => '1']]], 'remove of a type declared atomic: false')]
    public function aBatchNamingATypeItCannotWriteIsRefusedBeforeAnyWrite(string $reason, array $refused): void
    {
        // op0 adds an artist; op1 names a type a batch may not write, so the whole batch is
        // refused in pre-flight, before op0 writes anything.
        $before = $this->readJsonApi('/api/artists')->json('data');
        $this->assertIsArray($before);

        $response = $this->atomic([
            ['op' => 'add', 'data' => ['type' => 'artists', 'attributes' => ['name' => 'Ghost', 'slug' => 'ghost']]],
            $refused,
        ]);

        $response
            ->assertStatus(403)
            ->assertJsonPath('errors.0.code', 'ATOMIC_OPERATIONS_NOT_SUPPORTED');
        $detail = $response->json('errors.0.detail');
        $this->assertIsString($detail);
        $this->assertStringContainsString($reason, $detail);
        $this->readJsonApi('/api/artists')->assertJsonCount(\count($before), 'data');
    }

    #[Test]
    #[Group('spec:atomic')]
    public function aBatchOfTheOtherTypesStillCommits(): void
    {
        $this->atomic([
            ['op' => 'add', 'data' => ['type' => 'artists', 'attributes' => ['name' => 'Aphex Twin', 'slug' => 'aphex-twin']]],
        ])->assertOk()->assertJsonPath('atomic:results.0.data.attributes.name', 'Aphex Twin');
    }

    #[Test]
    #[Group('spec:atomic')]
    public function aBatchMayLinkToATypeItCannotWrite(): void
    {
        $draftId = $this->call('POST', '/api/drafts', [], [], [], [
            'HTTP_ACCEPT' => self::MEDIA_TYPE,
            'CONTENT_TYPE' => self::MEDIA_TYPE,
        ], (string) \json_encode(['data' => ['type' => 'drafts', 'attributes' => ['title' => 'Linked']]]))
            ->assertCreated()
            ->json('data.id');
        $this->assertIsString($draftId);

        $memoId = $this->atomic([[
            'op' => 'add',
            'data' => [
                'type' => 'memos',
                'attributes' => ['title' => 'About the draft'],
                'relationships' => ['draft' => ['data' => ['type' => 'drafts', 'id' => $draftId]]],
            ],
        ]])->assertOk()->json('atomic:results.0.data.id');
        $this->assertIsString($memoId);

        $this->readJsonApi('/api/memos/' . $memoId . '/relationships/draft')
            ->assertOk()
            ->assertJsonPath('data.type', 'drafts')
            ->assertJsonPath('data.id', $draftId);
    }

    #[Test]
    #[Group('spec:atomic')]
    public function aTypeDeclaredAtomicFalseIsStillWrittenOnItsOwn(): void
    {
        $this->call('POST', '/api/drafts', [], [], [], [
            'HTTP_ACCEPT' => self::MEDIA_TYPE,
            'CONTENT_TYPE' => self::MEDIA_TYPE,
        ], (string) \json_encode(['data' => ['type' => 'drafts', 'attributes' => ['title' => 'On its own']]]))
            ->assertCreated();
    }

    #[Test]
    #[Group('spec:openapi')]
    public function theDocumentLeavesTheTypesABatchCannotWriteOutOfTheBatch(): void
    {
        $factory = $this->app?->make(DocumentFactory::class);
        $this->assertInstanceOf(DocumentFactory::class, $factory);
        $schemas = $this->member($factory->forServer()->toArray(), 'components', 'schemas');

        foreach (['LedgersAtomicAdd', 'LedgersAtomicUpdate', 'DraftsAtomicAdd', 'DraftsAtomicUpdate'] as $name) {
            $this->assertArrayNotHasKey($name, $schemas);
        }
        $this->assertArrayHasKey('ArtistsAtomicAdd', $schemas);
        $this->assertSame(['albums', 'artists', 'memos'], \array_keys($this->member($schemas, 'AtomicAddOperation', 'properties', 'data', 'discriminator', 'mapping')));

        $excluded = static fn(string $type): array => ['properties' => ['type' => ['type' => 'string', 'const' => $type]], 'required' => ['type']];
        $this->assertSame(['not' => ['anyOf' => [$excluded('drafts'), $excluded('ledgers')]]], $this->member($schemas, 'AtomicRemoveOperation', 'properties', 'ref', 'allOf')[1] ?? null);
        $this->assertSame(['not' => $excluded('ledgers')], $this->member($schemas, 'AtomicRelationshipUpdateOperation', 'properties', 'ref', 'allOf')[1] ?? null);
    }

    #[Test]
    #[Group('spec:atomic')]
    public function aFailingOperationRollsBackTheWholeBatch(): void
    {
        $before = $this->readJsonApi('/api/artists')->json('data');
        $this->assertIsArray($before);
        $baseline = \count($before);

        // op0 adds an artist; op1 removes a non-existent album (a 404). The whole batch rolls
        // back at op1, so the op0 artist is NOT persisted.
        $response = $this->atomic([
            ['op' => 'add', 'data' => ['type' => 'artists', 'attributes' => ['name' => 'Ghost', 'slug' => 'ghost']]],
            ['op' => 'remove', 'ref' => ['type' => 'albums', 'id' => '999']],
        ]);

        $response
            ->assertStatus(404)
            ->assertJsonPath('errors.0.status', '404');

        // The failure is reported at the failing operation's index (op1).
        $pointer = $response->json('errors.0.source.pointer');
        $this->assertIsString($pointer);
        $this->assertStringStartsWith('/atomic:operations/1', $pointer);

        // Rolled back on BOTH providers: the artist count is unchanged.
        $after = $this->readJsonApi('/api/artists')->json('data');
        $this->assertIsArray($after);
        $this->assertCount($baseline, $after);
    }

    #[Test]
    #[Group('spec:atomic')]
    public function anOperationCanTargetItsEndpointByHref(): void
    {
        // An `href` target is resolved by matching it against the router (the same defaults a
        // direct call reads) — here a `remove` of the seeded album 1 by its self URL.
        $this->atomic([
            ['op' => 'remove', 'href' => '/api/albums/1'],
        ])->assertOk();

        // The remove committed: album 1 is gone on both providers.
        $this->readJsonApi('/api/albums/1')->assertStatus(404);
    }

    #[Test]
    #[Group('spec:atomic')]
    public function anUpdateOperationMutatesAndPersists(): void
    {
        // op:update is a PATCH — its `data.id` is the target (not a rejected client-generated
        // create id), so the mutated attribute persists on both providers.
        $this->atomic([
            ['op' => 'update', 'ref' => ['type' => 'albums', 'id' => '1'], 'data' => ['type' => 'albums', 'id' => '1', 'attributes' => ['title' => 'Kid A']]],
        ])
            ->assertOk()
            ->assertJsonPath('atomic:results.0.data.type', 'albums')
            ->assertJsonPath('atomic:results.0.data.id', '1')
            ->assertJsonPath('atomic:results.0.data.attributes.title', 'Kid A');

        $this->readJsonApi('/api/albums/1')->assertJsonPath('data.attributes.title', 'Kid A');
    }

    #[Test]
    #[Group('spec:atomic')]
    public function anUpdateNamingAnotherResourceThanItsTargetIsAConflict(): void
    {
        // The resource object names the resource it updates, as a PATCH body does.
        $this->atomic([
            ['op' => 'update', 'href' => '/api/albums/1', 'data' => ['type' => 'albums', 'id' => '2', 'attributes' => ['title' => 'Kid A']]],
        ])->assertStatus(409);

        $this->readJsonApi('/api/albums/1')->assertJsonPath('data.attributes.title', 'OK Computer');
    }

    #[Test]
    #[Group('spec:atomic')]
    public function aRelationshipTargetOperationSetsLinkageAfterCommit(): void
    {
        // op0 creates an artist under a local id; op1 targets album 1's `artist` relationship
        // (a `ref` carrying a relationship name, so its `data` IS linkage) and replaces it with
        // the just-created artist by `lid` — proving the relationship-target arm and the
        // linkage-lid rewrite path, committed durably.
        $response = $this->atomic([
            ['op' => 'add', 'data' => ['type' => 'artists', 'lid' => 'fresh', 'attributes' => ['name' => 'Boards of Canada', 'slug' => 'boards-of-canada']]],
            ['op' => 'update', 'ref' => ['type' => 'albums', 'id' => '1', 'relationship' => 'artist'], 'data' => ['type' => 'artists', 'lid' => 'fresh']],
        ]);

        $response->assertOk();
        $artistId = $response->json('atomic:results.0.data.id');
        $this->assertIsString($artistId);

        $this->readJsonApi('/api/albums/1')
            ->assertOk()
            ->assertJsonPath('data.relationships.artist.data.id', $artistId);
    }

    #[Test]
    #[Group('spec:atomic')]
    public function anUpdateNamesAResourceCreatedInTheBatchByItsLid(): void
    {
        $response = $this->atomic([
            ['op' => 'add', 'data' => ['type' => 'artists', 'lid' => 'fresh', 'attributes' => ['name' => 'Boards of Canada', 'slug' => 'boards-of-canada']]],
            ['op' => 'update', 'ref' => ['type' => 'artists', 'lid' => 'fresh'], 'data' => ['type' => 'artists', 'lid' => 'fresh', 'attributes' => ['name' => 'BoC']]],
        ]);

        $response->assertOk();
        $artistId = $response->json('atomic:results.0.data.id');
        $this->assertIsString($artistId);
        $response->assertJsonPath('atomic:results.1.data.id', $artistId);

        $this->readJsonApi('/api/artists/' . $artistId)
            ->assertOk()
            ->assertJsonPath('data.attributes.name', 'BoC');
    }

    #[Test]
    #[Group('spec:atomic')]
    public function anUpdateWhoseResourceObjectNamesNoIdIsRefusedAtItsData(): void
    {
        $response = $this->atomic([
            ['op' => 'update', 'ref' => ['type' => 'albums', 'id' => '1'], 'data' => ['type' => 'albums', 'id' => '1', 'attributes' => ['title' => 'First']]],
            ['op' => 'update', 'ref' => ['type' => 'albums', 'id' => '1'], 'data' => ['type' => 'albums', 'attributes' => ['title' => 'Second']]],
        ]);

        $response->assertStatus(400)
            ->assertJsonPath('errors.0.code', 'RESOURCE_ID_MISSING')
            ->assertJsonPath('errors.0.source.pointer', '/atomic:operations/1/data');

        // The batch rolled back, the first update included.
        $this->readJsonApi('/api/albums/1')->assertJsonPath('data.attributes.title', 'OK Computer');
    }

    #[Test]
    #[Group('spec:atomic')]
    public function anUnresolvableHrefIsRefused(): void
    {
        $this->assertBadHref(['op' => 'remove', 'href' => '/api/no-such-type/1'], 'ATOMIC_HREF_UNRESOLVABLE');
    }

    #[Test]
    #[Group('spec:atomic')]
    public function aRemoveAtAFilteredCollectionHrefIsRefused(): void
    {
        $this->assertBadHref(['op' => 'remove', 'href' => '/api/albums?filter[title]=x'], 'ATOMIC_HREF_INVALID');
    }

    #[Test]
    #[Group('spec:atomic')]
    public function aRemoveAtACollectionHrefIsRefused(): void
    {
        $this->assertBadHref(['op' => 'remove', 'href' => '/api/albums'], 'ATOMIC_HREF_INVALID');
    }

    #[Test]
    #[Group('spec:atomic')]
    public function anUpdateAtACollectionHrefIsRefused(): void
    {
        $this->assertBadHref(['op' => 'update', 'href' => '/api/albums', 'data' => ['type' => 'albums', 'id' => '1', 'attributes' => ['title' => 'Nope']]], 'ATOMIC_HREF_INVALID');
    }

    #[Test]
    #[Group('spec:atomic')]
    public function anHrefWithAQueryStringIsRefused(): void
    {
        $this->assertBadHref(['op' => 'remove', 'href' => '/api/albums/1?include=artist'], 'ATOMIC_HREF_INVALID');
    }

    #[Test]
    #[Group('spec:atomic')]
    public function anAddAtASingleResourceHrefIsRefused(): void
    {
        $this->assertBadHref(['op' => 'add', 'href' => '/api/artists/1', 'data' => ['type' => 'artists', 'attributes' => ['name' => 'Nope', 'slug' => 'nope']]], 'ATOMIC_HREF_INVALID');
    }

    #[Test]
    #[Group('spec:atomic')]
    public function anUpdateAtARelatedEndpointHrefIsRefused(): void
    {
        $this->assertBadHref(['op' => 'update', 'href' => '/api/albums/1/artist', 'data' => ['type' => 'artists', 'id' => '1']], 'ATOMIC_HREF_INVALID');
    }

    #[Test]
    #[Group('spec:atomic')]
    public function anAddAtACollectionHrefCreates(): void
    {
        $this->atomic([
            ['op' => 'add', 'href' => '/api/artists', 'data' => ['type' => 'artists', 'attributes' => ['name' => 'Via href', 'slug' => 'via-href']]],
        ])
            ->assertOk()
            ->assertJsonPath('atomic:results.0.data.attributes.name', 'Via href');
    }

    /**
     * A bad href in the second operation refuses the batch at that href before anything
     * is written: the first operation's artist never exists and album 1 survives.
     *
     * @param array<string, mixed> $operation
     */
    private function assertBadHref(array $operation, string $code): void
    {
        $before = $this->readJsonApi('/api/artists')->json('data');
        $this->assertIsArray($before);

        $this->atomic([
            ['op' => 'add', 'data' => ['type' => 'artists', 'attributes' => ['name' => 'Ghost', 'slug' => 'ghost']]],
            $operation,
        ])
            ->assertStatus(400)
            ->assertJsonCount(1, 'errors')
            ->assertJsonPath('errors.0.code', $code)
            ->assertJsonPath('errors.0.source.pointer', '/atomic:operations/1/href');

        $after = $this->readJsonApi('/api/artists')->json('data');
        $this->assertIsArray($after);
        $this->assertCount(\count($before), $after);
        $this->readJsonApi('/api/albums/1')->assertOk();
    }

    #[Test]
    #[Group('spec:atomic')]
    public function theBatchRequiresTheAtomicExtensionOnBothHeaders(): void
    {
        $operations = [['op' => 'add', 'data' => ['type' => 'artists', 'attributes' => ['name' => 'X', 'slug' => 'x']]]];

        // A plain Content-Type (no atomic ext) is a 415 — the extension's media-type contract.
        // The extension was not negotiated, so neither error declares it.
        $this->atomic($operations, contentType: self::MEDIA_TYPE)
            ->assertStatus(415)
            ->assertHeader('Content-Type', self::MEDIA_TYPE);

        // The atomic ext present on Content-Type but absent from Accept is a 406.
        $this->atomic($operations, accept: self::MEDIA_TYPE)
            ->assertStatus(406)
            ->assertHeader('Content-Type', self::MEDIA_TYPE);
    }

    #[Test]
    #[Group('spec:atomic')]
    public function anErrorRaisedBeforeTheBatchRunsDeclaresTheAtomicExt(): void
    {
        $this->atomicRaw('{"atomic:operations": []}')
            ->assertStatus(400)
            ->assertHeader('Content-Type', self::ATOMIC_MEDIA_TYPE);

        $this->atomicRaw('{"atomic:operations": [')
            ->assertStatus(400)
            ->assertHeader('Content-Type', self::ATOMIC_MEDIA_TYPE);

        $this->atomicRaw('{"atomic:operations": [{"op": "remove", "ref": {"type": "artists", "id": "1"}}]}', '?unknown=1')
            ->assertStatus(400)
            ->assertJsonPath('errors.0.source.parameter', 'unknown')
            ->assertHeader('Content-Type', self::ATOMIC_MEDIA_TYPE);

        $this->atomic([['op' => 'remove', 'href' => '/api/no-such-type/1']])
            ->assertStatus(400)
            ->assertHeader('Content-Type', self::ATOMIC_MEDIA_TYPE);

        $this->atomic([['op' => 'add', 'data' => ['type' => 'widgets', 'attributes' => ['name' => 'nope']]]])
            ->assertStatus(404)
            ->assertHeader('Content-Type', self::ATOMIC_MEDIA_TYPE);
    }

    #[Test]
    #[Group('spec:atomic')]
    public function anErrorInsideTheBatchDeclaresTheAtomicExt(): void
    {
        $this->atomic([['op' => 'remove', 'ref' => ['type' => 'albums', 'id' => '999']]])
            ->assertStatus(404)
            ->assertHeader('Content-Type', self::ATOMIC_MEDIA_TYPE);

        $this->atomic([['op' => 'add', 'data' => ['type' => 'artists', 'attributes' => ['slug' => 'nameless']]]])
            ->assertStatus(422)
            ->assertHeader('Content-Type', self::ATOMIC_MEDIA_TYPE);
    }

    #[Test]
    #[Group('spec:atomic')]
    public function aMethodTheEndpointDoesNotAcceptDeclaresTheAtomicExtOnlyWhenTheRequestNamedIt(): void
    {
        $this->call('GET', '/api/operations', [], [], [], ['HTTP_ACCEPT' => self::ATOMIC_MEDIA_TYPE])
            ->assertStatus(405)
            ->assertHeader('Content-Type', self::ATOMIC_MEDIA_TYPE);

        $this->call('GET', '/api/operations', [], [], [], ['HTTP_ACCEPT' => 'text/html, ' . self::ATOMIC_MEDIA_TYPE . ';q=0.9'])
            ->assertStatus(405)
            ->assertHeader('Content-Type', self::ATOMIC_MEDIA_TYPE);

        $this->call('GET', '/api/operations', [], [], [], ['HTTP_ACCEPT' => self::MEDIA_TYPE])
            ->assertStatus(405)
            ->assertHeader('Content-Type', self::MEDIA_TYPE);
    }

    #[Test]
    #[Group('spec:atomic')]
    #[DefineEnvironment('behindAuthMiddleware')]
    public function anAuthMiddleware401DeclaresTheAtomicExtOnlyWhenTheRequestNamedIt(): void
    {
        $operations = [['op' => 'remove', 'ref' => ['type' => 'artists', 'id' => '1']]];

        $this->atomic($operations)
            ->assertStatus(401)
            ->assertJsonPath('errors.0.code', 'AUTHENTICATION_REQUIRED')
            ->assertHeader('Content-Type', self::ATOMIC_MEDIA_TYPE);

        $this->atomic($operations, contentType: self::MEDIA_TYPE, accept: self::MEDIA_TYPE)
            ->assertStatus(401)
            ->assertJsonPath('errors.0.code', 'AUTHENTICATION_REQUIRED')
            ->assertHeader('Content-Type', self::MEDIA_TYPE);
    }

    #[Test]
    #[Group('spec:atomic')]
    public function aValidationErrorDeclaresTheAtomicExtOnlyWhenTheRequestNamedIt(): void
    {
        $body = '{"atomic:operations": [{"op": "remove", "ref": {"type": "artists", "id": "1"}}]}';

        $this->atomicRaw($body, '?unknown=1')
            ->assertStatus(400)
            ->assertHeader('Content-Type', self::ATOMIC_MEDIA_TYPE);

        // Without the ext the same request fails negotiation before its query is checked.
        $this->call('POST', '/api/operations?unknown=1', [], [], [], [
            'HTTP_ACCEPT' => self::MEDIA_TYPE,
            'CONTENT_TYPE' => self::MEDIA_TYPE,
        ], $body)
            ->assertStatus(415)
            ->assertHeader('Content-Type', self::MEDIA_TYPE);
    }

    #[Test]
    #[Group('spec:atomic')]
    public function aBatchTargetingAnUnregisteredTypeIsRefusedPreFlight(): void
    {
        // No persister is registered for `widgets`, so the pre-flight scan refuses the batch
        // before opening any transaction — a 404 (the routing-miss analogue inside a batch).
        $this->atomic([
            ['op' => 'add', 'data' => ['type' => 'widgets', 'attributes' => ['name' => 'nope']]],
        ])
            ->assertStatus(404)
            ->assertJsonPath('errors.0.code', 'ATOMIC_TARGET_TYPE_UNKNOWN');
    }

    /**
     * Puts the default server behind Laravel's `auth` middleware, which refuses a guest
     * before the batch's media types are negotiated.
     *
     * @param \Illuminate\Foundation\Application $app
     */
    protected function behindAuthMiddleware($app): void
    {
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $app['config'];
        $config->set('jsonapi.servers.default.middleware', ['auth']);
    }

    /**
     * Issues an Atomic Operations batch against `POST /api/operations`, carrying the atomic
     * `ext` media-type parameter on both Content-Type and Accept by default (overridable to
     * exercise the negotiation failures).
     *
     * @param list<array<string, mixed>> $operations
     *
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    protected function atomic(array $operations, ?string $contentType = null, ?string $accept = null): TestResponse
    {
        $body = (string) \json_encode(['atomic:operations' => $operations]);

        return $this->call('POST', '/api/operations', [], [], [], [
            'HTTP_ACCEPT' => $accept ?? self::ATOMIC_MEDIA_TYPE,
            'CONTENT_TYPE' => $contentType ?? self::ATOMIC_MEDIA_TYPE,
        ], $body);
    }

    /**
     * Posts a raw batch body, with the atomic ext on both headers, to `/api/operations`
     * followed by `$query`.
     *
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    protected function atomicRaw(string $body, string $query = ''): TestResponse
    {
        return $this->call('POST', '/api/operations' . $query, [], [], [], [
            'HTTP_ACCEPT' => self::ATOMIC_MEDIA_TYPE,
            'CONTENT_TYPE' => self::ATOMIC_MEDIA_TYPE,
        ], $body);
    }

    /**
     * The array at `$keys` inside `$value`.
     *
     * @param array<array-key, mixed> $value
     *
     * @return array<array-key, mixed>
     */
    private function member(array $value, string ...$keys): array
    {
        foreach ($keys as $key) {
            $value = $value[$key] ?? null;
            $this->assertIsArray($value, $key);
        }

        return $value;
    }

    /**
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    protected function readJsonApi(string $uri): TestResponse
    {
        return $this->get($uri, ['Accept' => self::MEDIA_TYPE]);
    }
}
