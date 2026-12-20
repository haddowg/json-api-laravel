<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature\FetchOneSelfLink;

use haddowg\JsonApi\Atomic\AtomicExtension;
use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\OpenApi\DocumentFactory;
use haddowg\JsonApiLaravel\Testing\InteractsWithJsonApi;
use haddowg\JsonApiLaravel\Tests\Fixtures\FetchOneSelfLink\FetchOneSelfLinkServiceProvider;
use haddowg\JsonApiLaravel\Tests\Support\InteractsWithOpenApiDocument;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\Test;

/**
 * A resource's `self` link names its fetch-one route, so a type whose operations leave
 * fetch-one out renders none, wherever its resources appear, and its relationship links are
 * untouched. Runs on Eloquent ({@see EloquentFetchOneSelfLinkTest}) and the in-memory witness
 * ({@see InMemoryFetchOneSelfLinkTest}).
 */
abstract class FetchOneSelfLinkTestCase extends Orchestra
{
    use InteractsWithJsonApi;
    use InteractsWithOpenApiDocument;

    private const string ATOMIC_MEDIA_TYPE = 'application/vnd.api+json; ext="' . AtomicExtension::URI . '"';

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
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $app['config'];
        $config->set('fetch_one_self_link.store', $this->store());

        return [JsonApiServiceProvider::class, FetchOneSelfLinkServiceProvider::class];
    }

    /**
     * @param \Illuminate\Foundation\Application $app
     */
    protected function defineEnvironment($app): void
    {
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $app['config'];
        $config->set('jsonapi.atomic_operations.enabled', true);
        $config->set('jsonapi.servers', [
            'default' => ['prefix' => 'api', 'middleware' => [], 'domain' => null],
            'archive' => ['prefix' => 'archive-api', 'middleware' => [], 'domain' => null],
        ]);
        $config->set('database.default', 'testing');
        $config->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        if ($this->store() === 'eloquent') {
            FetchOneSelfLinkServiceProvider::migrate();
        }
    }

    #[Test]
    public function aCreateOnlyTypesCreatedResourceCarriesNoSelfLink(): void
    {
        $response = $this->jsonApi()
            ->withResource('foReceipts', attributes: ['body' => 'paid in full'])
            ->post('/api/foReceipts')
            ->assertCreated();

        $id = $response->json('data.id');
        self::assertIsString($id);
        self::assertNull($response->json('data.links'));
        $response->assertHeaderMissing('Location');
        // Its relationship links still render.
        self::assertSame(
            'http://localhost/api/foReceipts/' . $id . '/relationships/note',
            $response->json('data.relationships.note.links.self.href'),
        );
        self::assertSame(
            'http://localhost/api/foReceipts/' . $id . '/note',
            $response->json('data.relationships.note.links.related.href'),
        );
    }

    #[Test]
    public function aCollectionOnlyTypesMembersCarryNoSelfLink(): void
    {
        $response = $this->jsonApi()->get('/api/foStamps')->assertOk();

        self::assertSame('1', $response->json('data.0.id'));
        self::assertNull($response->json('data.0.links'));
        $self = $response->json('links.self.href');
        self::assertIsString($self);
        self::assertStringStartsWith('http://localhost/api/foStamps', $self);
    }

    #[Test]
    public function anIncludedResourceOfSuchATypeCarriesNoSelfLink(): void
    {
        $response = $this->jsonApi()->withInclude('stamp')->get('/api/foNotes/1')->assertOk();

        self::assertSame('foStamps', $response->json('included.0.type'));
        self::assertNull($response->json('included.0.links'));
        // The type that serves its fetch-one keeps its self link and its relationship links.
        self::assertSame('http://localhost/api/foNotes/1', $response->json('data.links.self.href'));
        self::assertSame('http://localhost/api/foNotes/1/relationships/stamp', $response->json('data.relationships.stamp.links.self.href'));
        self::assertSame('http://localhost/api/foNotes/1/stamp', $response->json('data.relationships.stamp.links.related.href'));
    }

    #[Test]
    public function aRelatedResourceOfSuchATypeCarriesNoSelfLink(): void
    {
        $response = $this->jsonApi()->get('/api/foNotes/1/stamp')->assertOk();

        self::assertSame('foStamps', $response->json('data.type'));
        self::assertNull($response->json('data.links'));
    }

    #[Test]
    public function anAtomicResultOfSuchATypeCarriesNoSelfLink(): void
    {
        $body = (string) \json_encode(['atomic:operations' => [
            ['op' => 'add', 'data' => ['type' => 'foReceipts', 'attributes' => ['body' => 'one']]],
            ['op' => 'add', 'data' => ['type' => 'foNotes', 'attributes' => ['body' => 'two']]],
        ]]);

        $response = $this->call('POST', '/api/operations', [], [], [], [
            'HTTP_ACCEPT' => self::ATOMIC_MEDIA_TYPE,
            'CONTENT_TYPE' => self::ATOMIC_MEDIA_TYPE,
        ], $body)->assertOk();

        self::assertSame('foReceipts', $response->json('atomic:results.0.data.type'));
        self::assertNull($response->json('atomic:results.0.data.links'));
        $note = $response->json('atomic:results.1.data.id');
        self::assertIsString($note);
        self::assertSame('http://localhost/api/foNotes/' . $note, $response->json('atomic:results.1.data.links.self.href'));
    }

    #[Test]
    public function theDocumentDescribesTheSameTypesWithoutASelfLink(): void
    {
        $document = $this->resolve(DocumentFactory::class)->forServer('default')->toArray();

        foreach (['FoStamps', 'FoReceipts'] as $name) {
            $links = $this->arrayAt($document, 'components', 'schemas', $name . 'ResourceLinks');
            self::assertArrayNotHasKey('allOf', $links, $name);
            self::assertArrayNotHasKey('properties', $links, $name);
        }
        self::assertSame(
            ['$ref' => '#/components/schemas/ResourceLinks'],
            $this->at($document, 'components', 'schemas', 'FoNotesResource', 'properties', 'links'),
        );

        // A create's Location is documented where it is sent.
        self::assertArrayNotHasKey('headers', $this->arrayAt($document, 'paths', '/foReceipts', 'post', 'responses', '201'));
        self::assertIsArray($this->at($document, 'paths', '/foNotes', 'post', 'responses', '201', 'headers', 'Location'));
    }

    #[Test]
    public function aSingletonServingItsFetchKeepsItsSelfLink(): void
    {
        $response = $this->jsonApi()->get('/api/fo-profile')->assertOk();

        self::assertSame('http://localhost/api/fo-profile', $response->json('data.links.self.href'));

        $document = $this->resolve(DocumentFactory::class)->forServer('default')->toArray();
        self::assertSame(
            ['$ref' => '#/components/schemas/ResourceLinks'],
            $this->at($document, 'components', 'schemas', 'FoProfilesResource', 'properties', 'links'),
        );
    }

    #[Test]
    public function anUpdateOnlySingletonRendersNoSelfLink(): void
    {
        $this->jsonApi()->get('/api/fo-settings')->assertStatus(405);

        $response = $this->jsonApi()
            ->withResource('foSettings', '1', ['body' => 'changed'])
            ->patch('/api/fo-settings')
            ->assertOk();

        self::assertSame('changed', $response->json('data.attributes.body'));
        self::assertNull($response->json('data.links'));

        $document = $this->resolve(DocumentFactory::class)->forServer('default')->toArray();
        self::assertArrayNotHasKey('get', $this->arrayAt($document, 'paths', '/fo-settings'));
        $links = $this->arrayAt($document, 'components', 'schemas', 'FoSettingsResourceLinks');
        self::assertArrayNotHasKey('allOf', $links);
        self::assertArrayNotHasKey('properties', $links);
        self::assertSame(
            ['$ref' => '#/components/schemas/FoSettingsResourceLinks'],
            $this->at($document, 'components', 'schemas', 'FoSettingsResource', 'properties', 'links'),
        );
    }

    #[Test]
    public function eachServerRendersATypeByItsOwnOperations(): void
    {
        $served = $this->jsonApi()->get('/api/foBadges')->assertOk();
        self::assertSame('http://localhost/api/foBadges/1', $served->json('data.0.links.self.href'));
        $this->jsonApi()->get('/api/foBadges/1')->assertOk();

        $listed = $this->jsonApi()->get('/archive-api/foBadges')->assertOk();
        self::assertSame('1', $listed->json('data.0.id'));
        self::assertNull($listed->json('data.0.links'));
        $this->jsonApi()->get('/archive-api/foBadges/1')->assertNotFound();
    }

    #[Test]
    public function eachServersDocumentDescribesATypeByItsOwnOperations(): void
    {
        $factory = $this->resolve(DocumentFactory::class);

        $default = $factory->forServer('default')->toArray();
        self::assertArrayHasKey('/foBadges/{id}', $this->arrayAt($default, 'paths'));
        self::assertSame(
            ['$ref' => '#/components/schemas/ResourceLinks'],
            $this->at($default, 'components', 'schemas', 'FoBadgesResource', 'properties', 'links'),
        );

        $archive = $factory->forServer('archive')->toArray();
        self::assertArrayNotHasKey('/foBadges/{id}', $this->arrayAt($archive, 'paths'));
        $links = $this->arrayAt($archive, 'components', 'schemas', 'FoBadgesResourceLinks');
        self::assertArrayNotHasKey('allOf', $links);
        self::assertArrayNotHasKey('properties', $links);
        self::assertSame(
            ['$ref' => '#/components/schemas/FoBadgesResourceLinks'],
            $this->at($archive, 'components', 'schemas', 'FoBadgesResource', 'properties', 'links'),
        );
    }
}
