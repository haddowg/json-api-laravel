<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use haddowg\JsonApi\Atomic\AtomicExtension;
use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\OpenApi\DocumentFactory;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\Test;

/**
 * With `reject_read_only_relationships` on, a create or update body that sends a relationship
 * the client cannot write is a `403` naming each one, ahead of validation and of the
 * relation's replace guard; off, the relationship is ignored. Notes 1 to 3 are seeded, note 3
 * a child of note 1. Runs on the in-memory witness and Eloquent, as the Symfony bundle's
 * suite does.
 *
 * @internal
 */
abstract class ReadOnlyRelationshipRejectionConformanceTestCase extends Orchestra
{
    public const string MEDIA_TYPE = 'application/vnd.api+json';

    private const string ATOMIC = 'application/vnd.api+json; ext="' . AtomicExtension::URI . '"';

    private const string CODE = 'RELATIONSHIP_WRITE_PROHIBITED';

    abstract protected function conformanceServiceProvider(): string;

    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        /** @var class-string $provider */
        $provider = $this->conformanceServiceProvider();

        return [JsonApiServiceProvider::class, $provider];
    }

    /**
     * @param \Illuminate\Foundation\Application $app
     */
    protected function defineEnvironment($app): void
    {
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $app['config'];
        $config->set('jsonapi.atomic_operations.enabled', true);
        $config->set('jsonapi.reject_read_only_relationships', true);
    }

    /**
     * The `default` server's own setting, which wins over the global one.
     *
     * @param \Illuminate\Foundation\Application $app
     */
    protected function allowReadOnlyRelationships($app): void
    {
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $app['config'];
        $config->set('jsonapi.servers.default.reject_read_only_relationships', false);
    }

    /**
     * @param \Illuminate\Foundation\Application $app
     */
    protected function rejectReadOnlyAttributesToo($app): void
    {
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $app['config'];
        $config->set('jsonapi.reject_read_only_attributes', true);
    }

    protected function seedConformanceData(): void {}

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedConformanceData();
    }

    #[Test]
    #[DefineEnvironment('allowReadOnlyRelationships')]
    public function aServerWithTheSwitchOffIgnoresAReadOnlyRelationship(): void
    {
        $response = $this->create(['title' => 'Hello'], ['owner' => $this->toOne('2')]);

        $response->assertCreated();
        self::assertNull($this->partnerOf($this->idOf($response)));
    }

    #[Test]
    public function aCreateRejectsEveryRelationshipThatIsReadOnlyOnCreate(): void
    {
        $response = $this->create(['title' => 'Hello'], [
            'partner' => $this->toOne('2'),
            'reviewer' => $this->toOne('2'),
            'origin' => $this->toOne('2'),
            'owner' => $this->toOne('2'),
        ]);

        $response->assertForbidden();
        self::assertSame(
            [[self::CODE, '/data/relationships/owner'], [self::CODE, '/data/relationships/reviewer']],
            $this->errors($response),
        );
        // The same bytes the other adapter answers.
        self::assertSame(
            '{"errors":[{"status":"403","code":"RELATIONSHIP_WRITE_PROHIBITED","title":"Relationship write is prohibited","detail":"Relationship \'owner\' cannot be written in this request!","source":{"pointer":"\\/data\\/relationships\\/owner"}},'
            . '{"status":"403","code":"RELATIONSHIP_WRITE_PROHIBITED","title":"Relationship write is prohibited","detail":"Relationship \'reviewer\' cannot be written in this request!","source":{"pointer":"\\/data\\/relationships\\/reviewer"}}],"jsonapi":{"version":"1.1"}}',
            $response->getContent(),
        );
        $this->get('/api/roNotes', ['Accept' => self::MEDIA_TYPE])->assertOk()->assertJsonCount(3, 'data');
    }

    #[Test]
    public function aCreateWritesARelationshipThatIsReadOnlyOnUpdateOnly(): void
    {
        $response = $this->create(['title' => 'Hello'], ['origin' => $this->toOne('2')]);

        $response->assertCreated();
        self::assertSame('2', $this->partnerOf($this->idOf($response)));
    }

    #[Test]
    public function anUpdateRejectsARelationshipThatIsReadOnlyOnUpdate(): void
    {
        $response = $this->update('1', ['title' => 'Changed'], ['origin' => $this->toOne('2'), 'owner' => $this->toOne('2')]);

        $response->assertForbidden();
        self::assertSame(
            [[self::CODE, '/data/relationships/origin'], [self::CODE, '/data/relationships/owner']],
            $this->errors($response),
        );
        self::assertNull($this->partnerOf('1'));
        $this->get('/api/roNotes/1', ['Accept' => self::MEDIA_TYPE])->assertOk()->assertJsonPath('data.attributes.title', 'First');
    }

    #[Test]
    public function anUpdateWritesARelationshipThatIsReadOnlyOnCreateOnly(): void
    {
        $this->update('1', [], ['reviewer' => $this->toOne('2')])->assertOk();

        self::assertSame('2', $this->partnerOf('1'));
    }

    #[Test]
    public function aPredicateDecidesPerRequest(): void
    {
        $body = ['data' => ['type' => 'roNotes', 'attributes' => ['title' => 'Hello'], 'relationships' => ['sponsor' => $this->toOne('2')]]];

        $locked = $this->send('POST', '/api/roNotes', $body, ['HTTP_X_LOCKED' => '1']);
        $locked->assertForbidden();
        self::assertSame([[self::CODE, '/data/relationships/sponsor']], $this->errors($locked));

        $open = $this->send('POST', '/api/roNotes', $body);
        $open->assertCreated();
        self::assertSame('2', $this->partnerOf($this->idOf($open)));
    }

    #[Test]
    public function aHiddenReadOnlyRelationshipIsIgnored(): void
    {
        $response = $this->create(['title' => 'Hello'], ['secret' => $this->toOne('2')]);

        $response->assertCreated();
        self::assertNull($this->partnerOf($this->idOf($response)));
    }

    #[Test]
    public function theRejectionWinsOverAValidationFailure(): void
    {
        $this->create(['title' => 'x'], [])->assertStatus(422);

        $response = $this->create(['title' => 'x'], ['owner' => $this->toOne('2')]);
        $response->assertForbidden();
        self::assertSame([[self::CODE, '/data/relationships/owner']], $this->errors($response));
    }

    #[Test]
    public function theRejectionWinsOverTheReplaceGuard(): void
    {
        $response = $this->update('1', [], ['lockedChildren' => ['data' => []]]);
        $response->assertForbidden();
        self::assertSame([[self::CODE, '/data/relationships/lockedChildren']], $this->errors($response));

        // A relation the request may write still reaches its replace guard.
        $writable = $this->update('1', [], ['children' => ['data' => []]]);
        $writable->assertForbidden();
        self::assertSame([['FULL_REPLACEMENT_PROHIBITED', '/data/relationships/children']], $this->errors($writable));
    }

    #[Test]
    #[DefineEnvironment('allowReadOnlyRelationships')]
    public function aServerWithTheSwitchOffSkipsTheRelationshipBeforeItsReplaceGuard(): void
    {
        $this->update('1', [], ['lockedChildren' => ['data' => []]])->assertOk();

        $this->get('/api/roNotes/1/relationships/children', ['Accept' => self::MEDIA_TYPE])
            ->assertOk()
            ->assertJsonPath('data', [['type' => 'roNotes', 'id' => '3']]);
    }

    #[Test]
    public function aReadOnlyAttributeIsStillIgnored(): void
    {
        $this->create(['title' => 'Hello', 'author' => 'mallory'], [])
            ->assertCreated()
            ->assertJsonPath('data.attributes.author', 'system');
    }

    #[Test]
    #[DefineEnvironment('rejectReadOnlyAttributesToo')]
    public function aBodyOffendingBothWaysAnswersWithItsAttributeErrors(): void
    {
        $response = $this->create(['title' => 'Hello', 'author' => 'mallory'], ['owner' => $this->toOne('2')]);

        $response->assertForbidden();
        self::assertSame([['ATTRIBUTE_WRITE_PROHIBITED', '/data/attributes/author']], $this->errors($response));

        // Without the attribute the same server names the relationship.
        $response = $this->create(['title' => 'Hello'], ['owner' => $this->toOne('2')]);
        self::assertSame([[self::CODE, '/data/relationships/owner']], $this->errors($response));
    }

    #[Test]
    public function anActionTakingADocumentRejectsItsReadOnlyRelationships(): void
    {
        $created = ['data' => ['type' => 'roNotes', 'attributes' => ['title' => 'x'], 'relationships' => ['owner' => $this->toOne('2'), 'reviewer' => $this->toOne('2')]]];
        $response = $this->send('POST', '/api/roNotes/-actions/draft', $created);
        $response->assertForbidden();
        self::assertSame(
            [[self::CODE, '/data/relationships/owner'], [self::CODE, '/data/relationships/reviewer']],
            $this->errors($response),
        );

        // A PATCH is judged as an update.
        $updated = ['data' => ['type' => 'roNotes', 'id' => '1', 'attributes' => ['title' => 'Hello'], 'relationships' => ['origin' => $this->toOne('2')]]];
        $response = $this->send('PATCH', '/api/roNotes/-actions/draft', $updated);
        $response->assertForbidden();
        self::assertSame([[self::CODE, '/data/relationships/origin']], $this->errors($response));
    }

    #[Test]
    #[DefineEnvironment('allowReadOnlyRelationships')]
    public function anActionOnAServerWithTheSwitchOffIgnoresTheRelationship(): void
    {
        $body = ['data' => ['type' => 'roNotes', 'attributes' => ['title' => 'Hello'], 'relationships' => ['owner' => $this->toOne('2')]]];

        $this->send('POST', '/api/roNotes/-actions/draft', $body)->assertOk();
    }

    #[Test]
    public function anAtomicBatchRejectsTheOperationAndPointsAtIt(): void
    {
        $response = $this->atomic([
            ['op' => 'add', 'data' => ['type' => 'roNotes', 'attributes' => ['title' => 'Batch']]],
            ['op' => 'update', 'ref' => ['type' => 'roNotes', 'id' => '1'], 'data' => ['type' => 'roNotes', 'id' => '1', 'relationships' => ['origin' => $this->toOne('2'), 'owner' => $this->toOne('2')]]],
        ]);

        $response->assertForbidden();
        self::assertSame(
            [[self::CODE, '/atomic:operations/1/data/relationships/origin'], [self::CODE, '/atomic:operations/1/data/relationships/owner']],
            $this->errors($response),
        );
        // The batch rolled back its first operation.
        $this->get('/api/roNotes', ['Accept' => self::MEDIA_TYPE])->assertOk()->assertJsonCount(3, 'data');
    }

    #[Test]
    public function anAtomicAddIsJudgedAsACreate(): void
    {
        $response = $this->atomic([
            ['op' => 'add', 'data' => ['type' => 'roNotes', 'attributes' => ['title' => 'Batch'], 'relationships' => ['origin' => $this->toOne('2'), 'reviewer' => $this->toOne('2')]]],
        ]);

        $response->assertForbidden();
        self::assertSame([[self::CODE, '/atomic:operations/0/data/relationships/reviewer']], $this->errors($response));
    }

    #[Test]
    public function aPredicateDecidesPerRequestInsideAnAtomicBatch(): void
    {
        $operations = [
            ['op' => 'add', 'data' => ['type' => 'roNotes', 'attributes' => ['title' => 'Batch'], 'relationships' => ['sponsor' => $this->toOne('2')]]],
        ];

        $locked = $this->atomic($operations, ['HTTP_X_LOCKED' => '1']);
        $locked->assertForbidden();
        self::assertSame([[self::CODE, '/atomic:operations/0/data/relationships/sponsor']], $this->errors($locked));

        $this->atomic($operations)->assertOk();
        $this->get('/api/roNotes', ['Accept' => self::MEDIA_TYPE])->assertOk()->assertJsonCount(4, 'data');
    }

    #[Test]
    public function anOptedInDocumentListsTheRejectionError(): void
    {
        self::assertStringContainsString(self::CODE, $this->document());
    }

    #[Test]
    #[DefineEnvironment('allowReadOnlyRelationships')]
    public function aDocumentOfAServerWithTheSwitchOffLeavesTheErrorOut(): void
    {
        self::assertStringNotContainsString(self::CODE, $this->document());
    }

    private function document(): string
    {
        $documents = $this->app?->make(DocumentFactory::class);
        self::assertInstanceOf(DocumentFactory::class, $documents);

        return $documents->forServer('default')->toJsonString();
    }

    /**
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $relationships
     *
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function create(array $attributes, array $relationships): TestResponse
    {
        $data = ['type' => 'roNotes', 'attributes' => $attributes];
        if ($relationships !== []) {
            $data['relationships'] = $relationships;
        }

        return $this->send('POST', '/api/roNotes', ['data' => $data]);
    }

    /**
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $relationships
     *
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function update(string $id, array $attributes, array $relationships): TestResponse
    {
        $data = ['type' => 'roNotes', 'id' => $id, 'relationships' => $relationships];
        if ($attributes !== []) {
            $data['attributes'] = $attributes;
        }

        return $this->send('PATCH', '/api/roNotes/' . $id, ['data' => $data]);
    }

    /**
     * @param list<array<string, mixed>> $operations
     * @param array<string, string>      $server
     *
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function atomic(array $operations, array $server = []): TestResponse
    {
        return $this->call('POST', '/api/operations', [], [], [], $server + ['HTTP_ACCEPT' => self::ATOMIC, 'CONTENT_TYPE' => self::ATOMIC], (string) \json_encode(['atomic:operations' => $operations]));
    }

    /**
     * @return array{data: array{type: string, id: string}}
     */
    private function toOne(string $id): array
    {
        return ['data' => ['type' => 'roNotes', 'id' => $id]];
    }

    /**
     * @param TestResponse<\Symfony\Component\HttpFoundation\Response> $response
     */
    private function idOf(TestResponse $response): string
    {
        $id = $response->json('data.id');
        self::assertIsString($id);

        return $id;
    }

    private function partnerOf(string $id): ?string
    {
        $partner = $this->get('/api/roNotes/' . $id . '/relationships/partner', ['Accept' => self::MEDIA_TYPE])->assertOk()->json('data.id');
        self::assertTrue($partner === null || \is_string($partner));

        return $partner;
    }

    /**
     * @param TestResponse<\Symfony\Component\HttpFoundation\Response> $response
     *
     * @return list<array{0: mixed, 1: mixed}>
     */
    private function errors(TestResponse $response): array
    {
        $errors = $response->json('errors');
        self::assertIsArray($errors);

        $out = [];
        foreach ($errors as $error) {
            self::assertIsArray($error);
            $source = $error['source'] ?? null;
            $out[] = [$error['code'] ?? null, \is_array($source) ? ($source['pointer'] ?? null) : null];
        }
        \usort($out, static fn(array $a, array $b): int => \strcmp((string) \json_encode($a), (string) \json_encode($b)));

        return $out;
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $server
     *
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function send(string $method, string $uri, array $body, array $server = []): TestResponse
    {
        return $this->call($method, $uri, [], [], [], $server + ['HTTP_ACCEPT' => self::MEDIA_TYPE, 'CONTENT_TYPE' => self::MEDIA_TYPE], (string) \json_encode($body));
    }
}
