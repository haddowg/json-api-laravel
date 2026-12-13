<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use haddowg\JsonApi\Atomic\AtomicExtension;
use haddowg\JsonApiLaravel\Event\BeforeCommitEvent;
use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\Testing\InteractsWithJsonApi;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\Test;
use Workbench\App\BeforeCommit\BcScenario;

/**
 * A ledger checks its entries before the write commits: with entries, exactly one is a
 * default entry, and it is never named "invalid". An entry names its ledger, so every write of
 * an entry checks the ledger it leaves and the one it joins. The checks run once each, after
 * the last write of a single request or an Atomic Operations batch, and a failure rolls all of
 * it back with every failure located where the client sent the resource. Runs on the
 * in-memory witness ({@see InMemoryBeforeCommitConformanceTest}) and Eloquent
 * ({@see EloquentBeforeCommitConformanceTest}).
 */
abstract class BeforeCommitConformanceTestCase extends Orchestra
{
    use InteractsWithJsonApi;

    public const string ATOMIC_MEDIA_TYPE = 'application/vnd.api+json; ext="' . AtomicExtension::URI . '"';

    private const string NO_DEFAULT = 'A ledger with entries has exactly one default entry, not 0.';

    private const string TWO_DEFAULTS = 'A ledger with entries has exactly one default entry, not 2.';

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
        return [
            JsonApiServiceProvider::class,
            $this->conformanceServiceProvider(),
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
        $config->set('logging.default', 'null');
    }

    protected function seedConformanceData(): void {}

    protected function setUp(): void
    {
        parent::setUp();
        BcScenario::reset();
        $this->seedConformanceData();
    }

    protected function tearDown(): void
    {
        BcScenario::reset();
        parent::tearDown();
    }

    #[Test]
    public function aValidCreateChecksTheLedgerItJoins(): void
    {
        $this->jsonApi()->withDocument($this->entry('normal', '2'))->post('/api/bcEntries')->assertStatus(201);

        self::assertSame(['2'], BcScenario::$checked);
        self::assertSame(['default', 'normal', 'default', 'normal'], $this->kinds());
    }

    #[Test]
    public function aCreateThatBreaksItsLedgerRollsBack(): void
    {
        $response = $this->jsonApi()->withDocument($this->entry('default', '1'))->post('/api/bcEntries')->assertStatus(422);

        self::assertSame([$this->error(self::TWO_DEFAULTS, null, ['type' => 'bcLedgers', 'id' => '1'])], $response->json('errors'));
        self::assertSame(['default', 'normal', 'default'], $this->kinds());
    }

    #[Test]
    public function anUpdateOfTheCheckedResourceKeepsItsPointer(): void
    {
        $response = $this->jsonApi()->withDocument(['data' => ['type' => 'bcLedgers', 'id' => '1', 'attributes' => ['name' => 'invalid']]])
            ->patch('/api/bcLedgers/1')
            ->assertStatus(422);

        self::assertSame([$this->error('The ledger is marked invalid.', '/data/attributes/name', ['type' => 'bcLedgers', 'id' => '1'])], $response->json('errors'));
        self::assertSame(['first', 'second', 'invalid'], $this->ledgerNames());
    }

    #[Test]
    public function movingAnEntryChecksBothLedgersAndReportsEveryFailure(): void
    {
        $response = $this->jsonApi()->withDocument(['data' => [
            'type' => 'bcEntries',
            'id' => '1',
            'relationships' => ['ledger' => ['data' => ['type' => 'bcLedgers', 'id' => '2']]],
        ]])->patch('/api/bcEntries/1')->assertStatus(422);

        self::assertSame([
            $this->error(self::NO_DEFAULT, null, ['type' => 'bcLedgers', 'id' => '1']),
            $this->error(self::TWO_DEFAULTS, null, ['type' => 'bcLedgers', 'id' => '2']),
        ], $response->json('errors'));
        self::assertSame(['1', '2'], BcScenario::$checked);
        self::assertSame('1', $this->ledgerOf('1'));
    }

    #[Test]
    public function aRelationshipWriteChecksTheLedgerLeftAndTheLedgerJoined(): void
    {
        $response = $this->jsonApi()->withDocument(['data' => ['type' => 'bcLedgers', 'id' => '2']])
            ->patch('/api/bcEntries/1/relationships/ledger')
            ->assertStatus(422);

        self::assertSame([
            $this->error(self::NO_DEFAULT, null, ['type' => 'bcLedgers', 'id' => '1']),
            $this->error(self::TWO_DEFAULTS, null, ['type' => 'bcLedgers', 'id' => '2']),
        ], $response->json('errors'));
        self::assertSame('1', $this->ledgerOf('1'));
    }

    #[Test]
    public function aValidRelationshipWriteCommits(): void
    {
        $this->jsonApi()->withDocument(['data' => ['type' => 'bcLedgers', 'id' => '2']])
            ->patch('/api/bcEntries/2/relationships/ledger')
            ->assertOk();

        self::assertSame(['1', '2'], BcScenario::$checked);
        self::assertSame('2', $this->ledgerOf('2'));
    }

    #[Test]
    public function aDeleteChecksTheLedgerItLeaves(): void
    {
        $response = $this->jsonApi()->delete('/api/bcEntries/1')->assertStatus(422);

        self::assertSame([$this->error(self::NO_DEFAULT, null, ['type' => 'bcLedgers', 'id' => '1'])], $response->json('errors'));
        self::assertSame(['default', 'normal', 'default'], $this->kinds());

        BcScenario::reset();
        $this->jsonApi()->delete('/api/bcEntries/2')->assertNoContent();
        self::assertSame(['1'], BcScenario::$checked);
    }

    #[Test]
    public function aBatchBuildingALedgerPointsAtTheOperationThatAddedIt(): void
    {
        $response = $this->atomic([
            ['op' => 'add', 'data' => ['type' => 'bcLedgers', 'lid' => 'new', 'attributes' => ['name' => 'third']]],
            ['op' => 'add', 'data' => ['type' => 'bcEntries', 'attributes' => ['kind' => 'default'], 'relationships' => ['ledger' => ['data' => ['type' => 'bcLedgers', 'lid' => 'new']]]]],
            ['op' => 'add', 'data' => ['type' => 'bcEntries', 'attributes' => ['kind' => 'default'], 'relationships' => ['ledger' => ['data' => ['type' => 'bcLedgers', 'lid' => 'new']]]]],
        ])->assertStatus(422);

        self::assertSame(
            [$this->error(self::TWO_DEFAULTS, '/atomic:operations/0/data/relationships/entries', ['type' => 'bcLedgers', 'lid' => 'new'])],
            $response->json('errors'),
        );
        self::assertSame(['first', 'second', 'invalid'], $this->ledgerNames());
        self::assertSame(['default', 'normal', 'default'], $this->kinds());
    }

    #[Test]
    public function aValidBatchBuildingALedgerCommits(): void
    {
        $this->atomic([
            ['op' => 'add', 'data' => ['type' => 'bcLedgers', 'lid' => 'new', 'attributes' => ['name' => 'third']]],
            ['op' => 'add', 'data' => ['type' => 'bcEntries', 'attributes' => ['kind' => 'default'], 'relationships' => ['ledger' => ['data' => ['type' => 'bcLedgers', 'lid' => 'new']]]]],
            ['op' => 'add', 'data' => ['type' => 'bcEntries', 'attributes' => ['kind' => 'normal'], 'relationships' => ['ledger' => ['data' => ['type' => 'bcLedgers', 'lid' => 'new']]]]],
        ])->assertOk();

        self::assertSame(['4'], BcScenario::$checked);
        self::assertSame(['first', 'second', 'invalid', 'third'], $this->ledgerNames());
    }

    #[Test]
    public function aLedgerOnlyItsEntriesNamedPointsAtTheFirstOperationNamingIt(): void
    {
        $response = $this->atomic([
            ['op' => 'update', 'ref' => ['type' => 'bcLedgers', 'id' => '2'], 'data' => ['type' => 'bcLedgers', 'id' => '2', 'attributes' => ['name' => 'renamed']]],
            ['op' => 'update', 'ref' => ['type' => 'bcEntries', 'id' => '2'], 'data' => ['type' => 'bcEntries', 'id' => '2', 'attributes' => ['kind' => 'default']]],
            ['op' => 'update', 'ref' => ['type' => 'bcEntries', 'id' => '1'], 'data' => ['type' => 'bcEntries', 'id' => '1', 'attributes' => ['kind' => 'default']]],
        ])->assertStatus(422);

        self::assertSame(
            [$this->error(self::TWO_DEFAULTS, '/atomic:operations/1', ['type' => 'bcLedgers', 'id' => '1'])],
            $response->json('errors'),
        );
        self::assertSame(['2', '1'], BcScenario::$checked);
        self::assertSame(['first', 'second', 'invalid'], $this->ledgerNames());
    }

    #[Test]
    public function aBatchChecksEachLedgerOnce(): void
    {
        $this->atomic([
            ['op' => 'update', 'ref' => ['type' => 'bcEntries', 'id' => '1'], 'data' => ['type' => 'bcEntries', 'id' => '1', 'attributes' => ['kind' => 'default']]],
            ['op' => 'update', 'ref' => ['type' => 'bcEntries', 'id' => '2'], 'data' => ['type' => 'bcEntries', 'id' => '2', 'attributes' => ['kind' => 'other']]],
            ['op' => 'update', 'ref' => ['type' => 'bcEntries', 'id' => '2', 'relationship' => 'ledger'], 'data' => ['type' => 'bcLedgers', 'id' => '1']],
        ])->assertOk();

        self::assertSame(['1'], BcScenario::$checked);
        self::assertSame(['default', 'other', 'default'], $this->kinds());
    }

    #[Test]
    public function aLedgerTheBatchDeletesIsNotChecked(): void
    {
        $this->atomic([
            ['op' => 'update', 'ref' => ['type' => 'bcEntries', 'id' => '2'], 'data' => ['type' => 'bcEntries', 'id' => '2', 'attributes' => ['kind' => 'default']]],
            ['op' => 'remove', 'ref' => ['type' => 'bcLedgers', 'id' => '1']],
        ])->assertOk();

        self::assertSame([], BcScenario::$checked);
        self::assertSame(['second', 'invalid'], $this->ledgerNames());
    }

    #[Test]
    public function addingAnEntryToALedgerChecksTheLedgerItLeft(): void
    {
        $response = $this->jsonApi()->withDocument(['data' => [['type' => 'bcEntries', 'id' => '1']]])
            ->post('/api/bcLedgers/2/relationships/entries')
            ->assertStatus(422);

        self::assertSame([
            $this->error(self::NO_DEFAULT, null, ['type' => 'bcLedgers', 'id' => '1']),
            $this->error(self::TWO_DEFAULTS, null, ['type' => 'bcLedgers', 'id' => '2']),
        ], $response->json('errors'));
        self::assertSame(['1', '2'], BcScenario::$checked);
        self::assertSame('1', $this->ledgerOf('1'));
    }

    #[Test]
    public function removingAnEntryFromALedgerChecksItOnce(): void
    {
        $response = $this->jsonApi()->withDocument(['data' => [['type' => 'bcEntries', 'id' => '1']]])
            ->delete('/api/bcLedgers/1/relationships/entries')
            ->assertStatus(422);

        self::assertSame([$this->error(self::NO_DEFAULT, null, ['type' => 'bcLedgers', 'id' => '1'])], $response->json('errors'));
        self::assertSame(['1'], BcScenario::$checked);
        self::assertSame('1', $this->ledgerOf('1'));
    }

    #[Test]
    public function anUpdateReplacingALedgersEntriesChecksTheLedgersTheyLeft(): void
    {
        $response = $this->jsonApi()->withDocument(['data' => [
            'type' => 'bcLedgers',
            'id' => '2',
            'relationships' => ['entries' => ['data' => [['type' => 'bcEntries', 'id' => '3'], ['type' => 'bcEntries', 'id' => '1']]]],
        ]])->patch('/api/bcLedgers/2')->assertStatus(422);

        self::assertSame([
            $this->error(self::NO_DEFAULT, null, ['type' => 'bcLedgers', 'id' => '1']),
            $this->error(self::TWO_DEFAULTS, '/data/relationships/entries', ['type' => 'bcLedgers', 'id' => '2']),
        ], $response->json('errors'));
        self::assertSame('1', $this->ledgerOf('1'));
    }

    #[Test]
    public function aCreateTakingEntriesChecksTheLedgersTheyLeft(): void
    {
        $response = $this->jsonApi()->withDocument(['data' => [
            'type' => 'bcLedgers',
            'attributes' => ['name' => 'third'],
            'relationships' => ['entries' => ['data' => [['type' => 'bcEntries', 'id' => '1']]]],
        ]])->post('/api/bcLedgers')->assertStatus(422);

        self::assertSame([$this->error(self::NO_DEFAULT, null, ['type' => 'bcLedgers', 'id' => '1'])], $response->json('errors'));
        self::assertSame(['first', 'second', 'invalid'], $this->ledgerNames());
        self::assertSame('1', $this->ledgerOf('1'));
    }

    #[Test]
    public function aBatchMovingAnEntryReportsTheLedgerItLeftBeforeTheLedgerItJoined(): void
    {
        $response = $this->atomic([
            ['op' => 'add', 'ref' => ['type' => 'bcLedgers', 'id' => '2', 'relationship' => 'entries'], 'data' => [['type' => 'bcEntries', 'id' => '1']]],
        ])->assertStatus(422);

        self::assertSame([
            $this->error(self::NO_DEFAULT, '/atomic:operations/0', ['type' => 'bcLedgers', 'id' => '1']),
            $this->error(self::TWO_DEFAULTS, '/atomic:operations/0/data/relationships/entries', ['type' => 'bcLedgers', 'id' => '2']),
        ], $response->json('errors'));
        self::assertSame('1', $this->ledgerOf('1'));
    }

    #[Test]
    public function aWritingActionQueuesTheLedgerItChanged(): void
    {
        $response = $this->jsonApi()->withHeader('Content-Type', 'application/vnd.api+json')->post('/api/bcLedgers/1/-actions/spoil')->assertStatus(422);

        self::assertSame([$this->error('The ledger is marked invalid.', null, ['type' => 'bcLedgers', 'id' => '1'])], $response->json('errors'));
        self::assertSame(['first', 'second', 'invalid'], $this->ledgerNames());
    }

    #[Test]
    public function aBeforeHookQueuesALedgerForASingleWrite(): void
    {
        BcScenario::$queueOnNoteCreate = '3';

        $response = $this->jsonApi()->withDocument(['data' => ['type' => 'bcNotes', 'attributes' => ['body' => 'hello']]])->post('/api/bcNotes')->assertStatus(422);

        self::assertSame([$this->error('The ledger is marked invalid.', null, ['type' => 'bcLedgers', 'id' => '3'])], $response->json('errors'));
        self::assertSame([], $this->column('/api/bcNotes', 'body'));
    }

    #[Test]
    public function aBeforeHookQueuesALedgerIntoTheBatch(): void
    {
        BcScenario::$queueOnNoteCreate = '3';

        $response = $this->atomic([
            ['op' => 'update', 'ref' => ['type' => 'bcLedgers', 'id' => '2'], 'data' => ['type' => 'bcLedgers', 'id' => '2', 'attributes' => ['name' => 'renamed']]],
            ['op' => 'add', 'data' => ['type' => 'bcNotes', 'attributes' => ['body' => 'hello']]],
        ])->assertStatus(422);

        self::assertSame(
            [$this->error('The ledger is marked invalid.', '/atomic:operations/1', ['type' => 'bcLedgers', 'id' => '3'])],
            $response->json('errors'),
        );
        self::assertSame([], $this->column('/api/bcNotes', 'body'));
        self::assertSame(['first', 'second', 'invalid'], $this->ledgerNames());
    }

    #[Test]
    public function eachCheckedEntityIsDispatchedOnceAndAnUncheckedWriteDispatchesNothing(): void
    {
        $dispatched = [];
        Event::listen(BeforeCommitEvent::class, static function (BeforeCommitEvent $event) use (&$dispatched): void {
            $dispatched[] = $event->type;
        });

        $this->jsonApi()->withDocument(['data' => ['type' => 'bcNotes', 'attributes' => ['body' => 'hello']]])->post('/api/bcNotes')->assertStatus(201);
        self::assertSame([], $dispatched);

        $this->jsonApi()->withDocument($this->entry('normal', '2'))->post('/api/bcEntries')->assertStatus(201);
        self::assertSame(['bcLedgers'], $dispatched);
    }

    #[Test]
    public function aTypeCheckedBeforeCommitNeedsATransactionalPersister(): void
    {
        $this->withoutExceptionHandling();

        try {
            $this->jsonApi()->withDocument(['data' => ['type' => 'bcLoose', 'attributes' => ['body' => 'loose']]])->post('/api/bcLoose');
            self::fail('The write of a type checked before commit ran on a persister that cannot transact.');
        } catch (\LogicException $exception) {
            self::assertStringContainsString('The JSON:API type "bcLoose" is validated before commit', $exception->getMessage());
        }

        self::assertSame([], $this->column('/api/bcLoose', 'body'));
    }

    /**
     * @param array<string, string> $resource
     *
     * @return array<string, mixed>
     */
    private function error(string $detail, ?string $pointer, array $resource): array
    {
        $error = ['meta' => ['resource' => $resource], 'status' => '422', 'code' => 'VALIDATION_FAILED', 'title' => 'Unprocessable Entity', 'detail' => $detail];
        if ($pointer !== null) {
            $error['source'] = ['pointer' => $pointer];
        }

        return $error;
    }

    /**
     * @return array<string, mixed>
     */
    private function entry(string $kind, string $ledger): array
    {
        return ['data' => [
            'type' => 'bcEntries',
            'attributes' => ['kind' => $kind],
            'relationships' => ['ledger' => ['data' => ['type' => 'bcLedgers', 'id' => $ledger]]],
        ]];
    }

    /**
     * @param list<array<string, mixed>> $operations
     *
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    protected function atomic(array $operations): TestResponse
    {
        return $this->call('POST', '/api/operations', [], [], [], [
            'HTTP_ACCEPT' => self::ATOMIC_MEDIA_TYPE,
            'CONTENT_TYPE' => self::ATOMIC_MEDIA_TYPE,
        ], (string) \json_encode(['atomic:operations' => $operations]));
    }

    /**
     * @return list<string>
     */
    private function kinds(): array
    {
        return $this->column('/api/bcEntries', 'kind');
    }

    /**
     * @return list<string>
     */
    private function ledgerNames(): array
    {
        return $this->column('/api/bcLedgers', 'name');
    }

    private function ledgerOf(string $entry): ?string
    {
        $id = $this->jsonApi()->get('/api/bcEntries/' . $entry . '/relationships/ledger')->assertOk()->json('data.id');

        return \is_string($id) ? $id : null;
    }

    /**
     * @return list<string>
     */
    private function column(string $uri, string $attribute): array
    {
        $data = $this->jsonApi()->get($uri)->assertOk()->json('data');
        self::assertIsArray($data);

        $values = [];
        foreach ($data as $resource) {
            self::assertIsArray($resource);
            $attributes = $resource['attributes'] ?? null;
            self::assertIsArray($attributes);
            self::assertIsString($attributes[$attribute] ?? null);
            $values[] = $attributes[$attribute];
        }

        return $values;
    }
}
