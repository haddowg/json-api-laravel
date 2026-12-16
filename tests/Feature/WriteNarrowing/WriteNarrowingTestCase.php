<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Feature\WriteNarrowing;

use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\OpenApi\DocumentFactory;
use haddowg\JsonApiLaravel\Testing\InteractsWithJsonApi;
use haddowg\JsonApiLaravel\Tests\Fixtures\WriteNarrowing\WriteNarrowingServiceProvider;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\Test;

/**
 * A rule declared inside `onUpdate()` narrows what an update may send, so it judges a
 * value the request sends and never the stored value of a member the request left out.
 * Task 1 stores a value outside every such rule. Rules that read more than their own
 * member keep seeing the stored values: a comparison with another field and a `when()`.
 * Runs on Eloquent ({@see EloquentWriteNarrowingTest}) and the in-memory witness
 * ({@see InMemoryWriteNarrowingTest}).
 */
abstract class WriteNarrowingTestCase extends Orchestra
{
    use InteractsWithJsonApi;

    private const string ATOMIC = 'application/vnd.api+json; ext="https://jsonapi.org/ext/atomic"';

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
        $config->set('write_narrowing.store', $this->store());

        return [JsonApiServiceProvider::class, WriteNarrowingServiceProvider::class];
    }

    /**
     * @param \Illuminate\Foundation\Application $app
     */
    protected function defineEnvironment($app): void
    {
        /** @var \Illuminate\Contracts\Config\Repository $config */
        $config = $app['config'];
        $config->set('app.debug', false);
        $config->set('logging.default', 'null');
        $config->set('database.default', 'testing');
        $config->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $config->set('jsonapi.atomic_operations.enabled', true);
    }

    protected function defineDatabaseMigrations(): void
    {
        if ($this->store() === 'eloquent') {
            WriteNarrowingServiceProvider::migrate();
        }
    }

    #[Test]
    public function anUpdateSendingOnlyOtherAttributesLeavesTheStoredValuesUnjudged(): void
    {
        $response = $this->patchTask(['label' => 'Renamed']);

        $response->assertStatus(200);
        $response->assertJsonPath('data.attributes.label', 'Renamed');
        $response->assertJsonPath('data.attributes.state', 'completed');
        $response->assertJsonPath('data.attributes.priority', 9);
        $response->assertJsonPath('data.attributes.note', '');
        $response->assertJsonPath('data.attributes.code', 'LEGACY-01');
        $response->assertJsonPath('data.attributes.tags', ['one', 'two', 'three']);
        $response->assertJsonPath('data.attributes.window', ['mode' => 'legacy', 'size' => 3]);
        $response->assertJsonPath('data.attributes.step', ['kind' => 'wait', 'seconds' => 600]);
        $response->assertJsonPath('data.attributes.contact', ['phone' => '555 0100']);
    }

    #[Test]
    public function anUpdateSendingAValueTheNarrowingAllowsIsAccepted(): void
    {
        $response = $this->patchTask(['state' => 'cancelled']);

        $response->assertStatus(200);
        $response->assertJsonPath('data.attributes.state', 'cancelled');
    }

    #[Test]
    public function anUpdateSendingAValueOutsideTheNarrowingIsRefusedAtThatMember(): void
    {
        $cases = [
            'state' => 'completed',
            'note' => '',
            'slug' => 'gamma',
            'tags' => ['one', 'two', 'three'],
        ];

        foreach ($cases as $name => $value) {
            self::assertSame(['/data/attributes/' . $name], $this->refusedAt($this->patchTask([$name => $value])), $name);
        }

        // Both rules of one member report.
        self::assertSame(['/data/attributes/code', '/data/attributes/code'], $this->refusedAt($this->patchTask(['code' => 'LEGACY-01'])));

        // Sending priority also brings in the comparison the stored ceiling declares with it.
        self::assertSame(['/data/attributes/priority', '/data/attributes/ceiling'], $this->refusedAt($this->patchTask(['priority' => 9])));
    }

    #[Test]
    public function aNestedMemberIsJudgedOnlyWhenItsObjectIsSent(): void
    {
        // The object replaces the stored one, so every member it carries was sent.
        self::assertSame(['/data/attributes/window/mode'], $this->refusedAt($this->patchTask(['window' => ['mode' => 'legacy', 'size' => 4]])));

        $this->patchTask(['window' => ['mode' => 'auto', 'size' => 4]])->assertStatus(200);

        // A member the sent object leaves out is not judged either.
        $this->patchTask(['window' => ['size' => 5]])->assertStatus(200);
    }

    #[Test]
    public function aUnionVariantsMemberAndASchemaAreJudgedOnlyWhenSent(): void
    {
        // The stored step and contact are outside their update rules, and the first test
        // shows an update leaving them out passes.
        self::assertSame(['/data/attributes/step/seconds'], $this->refusedAt($this->patchTask(['step' => ['kind' => 'wait', 'seconds' => 600]])));
        self::assertSame(['/data/attributes/contact'], $this->refusedAt($this->patchTask(['contact' => ['phone' => '555 0100']])));

        $this->patchTask(['step' => ['kind' => 'wait', 'seconds' => 30], 'contact' => ['address' => 'ops@example.test']])->assertStatus(200);
    }

    #[Test]
    public function aComparisonDeclaredForUpdatesStillReadsTheStoredSibling(): void
    {
        // ceiling >= priority. The stored ceiling of 3 is below a priority the request sets to 4.
        self::assertSame(['/data/attributes/ceiling'], $this->refusedAt($this->patchTask(['priority' => 4])));

        // A ceiling the request sends is compared with the stored priority of 9.
        self::assertSame(['/data/attributes/ceiling'], $this->refusedAt($this->patchTask(['ceiling' => 4])));

        $this->patchTask(['ceiling' => 10])->assertStatus(200);
    }

    #[Test]
    public function aConditionalRuleDeclaredForUpdatesStillJudgesTheStoredValue(): void
    {
        self::assertSame(['/data/attributes/reason'], $this->refusedAt($this->patchTask(['label' => 'Audited'])));
    }

    #[Test]
    public function aFillHookReceivesOnlyAValueTheNarrowingAllowed(): void
    {
        $response = $this->patchTask(['slug' => 'beta']);
        $response->assertStatus(200);
        $response->assertJsonPath('data.attributes.slug', 'filled-beta');

        // The hook's own value is outside the narrowing, and a later update leaves it alone.
        $this->patchTask(['label' => 'Renamed'])->assertStatus(200);
    }

    #[Test]
    public function aRelationsUpdateRulesJudgeOnlyALinkageTheRequestSends(): void
    {
        // Task 1 has two watchers and no parent, and the update sends neither relation.
        $this->patchTask(['label' => 'Renamed'])->assertStatus(200);

        self::assertSame(
            ['/data/relationships/watchers/data'],
            $this->refusedAt($this->patchTask([], ['watchers' => ['data' => [['type' => 'wn-tasks', 'id' => '2'], ['type' => 'wn-tasks', 'id' => '3']]]])),
        );
        self::assertSame(['/data/relationships/parent/data'], $this->refusedAt($this->patchTask([], ['parent' => ['data' => null]])));
    }

    #[Test]
    public function anAtomicUpdateFollowsTheSameRule(): void
    {
        $ref = ['type' => 'wn-tasks', 'id' => '1'];

        $this->atomic([['op' => 'update', 'ref' => $ref, 'data' => $ref + ['attributes' => ['label' => 'Renamed']]]])->assertStatus(200);

        self::assertSame(
            ['/atomic:operations/0/data/attributes/state'],
            $this->refusedAt($this->atomic([['op' => 'update', 'ref' => $ref, 'data' => $ref + ['attributes' => ['state' => 'running']]]])),
        );
    }

    #[Test]
    public function theDocumentNarrowsOnlyTheUpdateBody(): void
    {
        $app = $this->app;
        \assert($app !== null);
        $factory = $app->make(DocumentFactory::class);
        \assert($factory instanceof DocumentFactory);
        $document = $factory->forServer('default')->toArray();
        $schemas = \is_array($document['components'] ?? null) ? ($document['components']['schemas'] ?? null) : null;
        self::assertIsArray($schemas);

        // A read renders any case, and an update body may leave every member out.
        $read = $schemas['WnTasksAttributes'] ?? null;
        self::assertIsArray($read);
        self::assertIsArray($read['properties'] ?? null);
        self::assertSame(['type' => 'string', 'allOf' => [['$ref' => '#/components/schemas/WnState']]], $read['properties']['state'] ?? null);

        $update = $schemas['WnTasksUpdateAttributes'] ?? null;
        self::assertIsArray($update);
        self::assertIsArray($update['properties'] ?? null);
        $state = $update['properties']['state'] ?? null;
        self::assertIsArray($state);
        self::assertSame(['cancelled', 'queued'], $state['enum'] ?? null);
        self::assertArrayNotHasKey('required', $update);
    }

    /**
     * @param array<string, mixed> $attributes
     * @param array<string, mixed> $relationships
     *
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function patchTask(array $attributes, array $relationships = []): TestResponse
    {
        $data = ['type' => 'wn-tasks', 'id' => '1'];
        if ($attributes !== []) {
            $data['attributes'] = $attributes;
        }
        if ($relationships !== []) {
            $data['relationships'] = $relationships;
        }

        return $this->sendJsonApiRequest('PATCH', '/api/wn-tasks/1', ['data' => $data], []);
    }

    /**
     * @param list<array<string, mixed>> $operations
     *
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function atomic(array $operations): TestResponse
    {
        return $this->call('POST', '/api/operations', [], [], [], [
            'HTTP_ACCEPT' => self::ATOMIC,
            'CONTENT_TYPE' => self::ATOMIC,
        ], (string) \json_encode(['atomic:operations' => $operations]));
    }

    /**
     * The pointer of each error of a `422`.
     *
     * @param TestResponse<\Symfony\Component\HttpFoundation\Response> $response
     *
     * @return list<mixed>
     */
    private function refusedAt(TestResponse $response): array
    {
        self::assertSame(422, $response->getStatusCode(), (string) $response->getContent());
        $errors = $response->json('errors');
        self::assertIsArray($errors);

        $pointers = [];
        foreach ($errors as $error) {
            self::assertIsArray($error);
            self::assertSame('422', $error['status'] ?? null);
            $source = $error['source'] ?? null;
            $pointers[] = \is_array($source) ? ($source['pointer'] ?? null) : null;
        }

        return $pointers;
    }
}
