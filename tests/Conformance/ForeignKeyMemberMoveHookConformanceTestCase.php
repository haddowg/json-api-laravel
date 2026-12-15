<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use haddowg\JsonApi\Atomic\AtomicExtension;
use haddowg\JsonApi\Resource\Field\Accessor;
use haddowg\JsonApiLaravel\Event\BeforeMemberMoveEvent;
use haddowg\JsonApiLaravel\Event\BeforeRelationshipMutateEvent;
use haddowg\JsonApiLaravel\Event\BeforeSaveEvent;
use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\OpenApi\DocumentFactory;
use haddowg\JsonApiLaravel\Testing\InteractsWithJsonApi;
use haddowg\JsonApiLaravel\Tests\Fixtures\MemberMove\MemberLocked;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\Test;

/**
 * `BeforeMemberMoveEvent` on a relation written through a foreign key: `fk-teams` takes
 * `fk-members` through their `team`, and the creatable `fk-squads` takes `fk-items` through
 * their `owner` field. Team 1 holds members 1 to 3 and team 2 member 4. A listener refuses
 * moving member 1, "Ann", and item 1, "One".
 */
abstract class ForeignKeyMemberMoveHookConformanceTestCase extends Orchestra
{
    use InteractsWithJsonApi;

    private const string ATOMIC = 'application/vnd.api+json; ext="' . AtomicExtension::URI . '"';

    /**
     * Each event the suite listens to, in the order it fired.
     *
     * @var list<object>
     */
    private array $events = [];

    /**
     * @return list<class-string>
     */
    abstract protected function conformanceServiceProviders(): array;

    /**
     * @param \Illuminate\Foundation\Application $app
     *
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [JsonApiServiceProvider::class, ...$this->conformanceServiceProviders()];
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

    protected function seedConformanceData(): void {}

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedConformanceData();

        Event::listen(function (BeforeSaveEvent|BeforeRelationshipMutateEvent $event): void {
            $this->events[] = $event;
        });
        Event::listen(function (BeforeMemberMoveEvent $event): void {
            $this->events[] = $event;
            if (Accessor::get($event->member, 'name') === 'Ann' || Accessor::get($event->member, 'title') === 'One') {
                throw new MemberLocked();
            }
        });
    }

    #[Test]
    public function anAddCarriesTheMemberAndTheParentItLeaves(): void
    {
        $this->jsonApi()->withData([$this->member('2')])->post('/api/fk-teams/2/relationships/members')->assertSuccessful();

        $moves = $this->moves();
        self::assertCount(1, $moves);
        self::assertSame('fk-teams', $moves[0]->type);
        self::assertSame('members', $moves[0]->relation->name());
        self::assertSame('2', $this->idOf($moves[0]->parent));
        self::assertSame('2', $this->idOf($moves[0]->member));
        self::assertNotNull($moves[0]->from);
        self::assertSame('1', $this->idOf($moves[0]->from));
        // The move is gated ahead of the before hook.
        self::assertInstanceOf(BeforeMemberMoveEvent::class, $this->events[0]);
        self::assertInstanceOf(BeforeRelationshipMutateEvent::class, $this->events[1]);
    }

    #[Test]
    public function aListenerRefusesAnAdd(): void
    {
        $this->assertLocked($this->jsonApi()->withData([$this->member('1')])->post('/api/fk-teams/2/relationships/members'));
        self::assertSame([], $this->hooks());
    }

    #[Test]
    public function aListenerRefusesAReplace(): void
    {
        $this->assertLocked($this->jsonApi()->withData([$this->member('4'), $this->member('2'), $this->member('1')])->patch('/api/fk-teams/2/relationships/members'));
        self::assertSame([], $this->hooks());
    }

    #[Test]
    public function aListenerRefusesAnUpdateNamingTheMember(): void
    {
        $response = $this->jsonApi()
            ->withResource('fk-teams', '2', ['name' => 'Renamed'], ['members' => ['data' => [$this->member('4'), $this->member('1')]]])
            ->patch('/api/fk-teams/2');

        $this->assertLocked($response);
        self::assertSame([], $this->hooks());
        $this->jsonApi()->get('/api/fk-teams/2')->assertOk()->assertJsonPath('data.attributes.name', 'Blue');
    }

    #[Test]
    public function aListenerRefusesACreateNamingTheMember(): void
    {
        $response = $this->jsonApi()
            ->withResource('fk-squads', null, ['name' => 'Green'], ['items' => ['data' => [['type' => 'fk-items', 'id' => '2'], ['type' => 'fk-items', 'id' => '1']]]])
            ->post('/api/fk-squads');

        $response->assertStatus(409)->assertJsonPath('errors.0.code', 'MEMBER_LOCKED');
        // Nothing was stored and no hook ran.
        self::assertSame([], $this->hooks());
        $this->jsonApi()->get('/api/fk-items/2')->assertOk()->assertJsonPath('data.attributes.owner', 'ada');
    }

    #[Test]
    public function aCreateMovesAMemberTheListenerAllows(): void
    {
        $created = $this->jsonApi()
            ->withResource('fk-squads', null, ['name' => 'Green'], ['items' => ['data' => [['type' => 'fk-items', 'id' => '2']]]])
            ->post('/api/fk-squads')
            ->assertCreated();

        $moves = $this->moves();
        self::assertCount(1, $moves);
        self::assertSame('fk-squads', $moves[0]->type);
        self::assertSame('2', $this->idOf($moves[0]->member));
        self::assertInstanceOf(BeforeMemberMoveEvent::class, $this->events[0]);
        $this->jsonApi()->get('/api/fk-items/2')->assertOk()->assertJsonPath('data.attributes.owner', $created->json('data.id'));
    }

    #[Test]
    public function aListenerRefusesInsideAnAtomicBatch(): void
    {
        $response = $this->atomic([
            ['op' => 'update', 'ref' => ['type' => 'fk-teams', 'id' => '2'], 'data' => ['type' => 'fk-teams', 'id' => '2', 'attributes' => ['name' => 'Renamed']]],
            ['op' => 'add', 'ref' => ['type' => 'fk-teams', 'id' => '2', 'relationship' => 'members'], 'data' => [$this->member('1')]],
        ]);

        $this->assertLocked($response);
        // The batch rolled back its first operation.
        $this->jsonApi()->get('/api/fk-teams/2')->assertOk()->assertJsonPath('data.attributes.name', 'Blue');
    }

    #[Test]
    public function theDocumentOffersTheListenersErrorOnTheOperationsItsScopeNames(): void
    {
        $documents = $this->app?->make(DocumentFactory::class);
        self::assertInstanceOf(DocumentFactory::class, $documents);
        /** @var array<string, mixed> $document */
        $document = \json_decode($documents->forServer('default')->toJsonString(), true, 512, \JSON_THROW_ON_ERROR);

        $offering = [];
        foreach ((array) ($document['paths'] ?? []) as $path => $operations) {
            foreach ((array) $operations as $method => $operation) {
                if (\str_contains((string) \json_encode($operation), 'MEMBER_LOCKED')) {
                    $offering[] = \strtoupper((string) $method) . ' ' . $path;
                }
            }
        }
        \sort($offering);

        self::assertSame([
            'PATCH /fk-teams/{id}',
            'PATCH /fk-teams/{id}/relationships/members',
            'POST /fk-teams/{id}/relationships/members',
            'POST /operations',
        ], $offering);
    }

    /**
     * @param TestResponse<\Symfony\Component\HttpFoundation\Response> $response
     */
    private function assertLocked(TestResponse $response): void
    {
        $response->assertStatus(409)->assertJsonPath('errors.0.code', 'MEMBER_LOCKED');
        self::assertSame(['1', '2', '3'], $this->membersOf('1'));
        self::assertSame(['4'], $this->membersOf('2'));
    }

    /**
     * @return list<BeforeMemberMoveEvent>
     */
    private function moves(): array
    {
        return \array_values(\array_filter($this->events, static fn(object $event): bool => $event instanceof BeforeMemberMoveEvent));
    }

    /**
     * The before hooks that ran.
     *
     * @return list<object>
     */
    private function hooks(): array
    {
        return \array_values(\array_filter($this->events, static fn(object $event): bool => !$event instanceof BeforeMemberMoveEvent));
    }

    /**
     * @return list<string>
     */
    private function membersOf(string $team): array
    {
        $members = $this->jsonApi()->get('/api/fk-teams/' . $team . '/relationships/members?page[size]=10')->assertOk()->json('data');
        self::assertIsArray($members);
        $ids = [];
        foreach ($members as $member) {
            self::assertIsArray($member);
            self::assertIsString($member['id'] ?? null);
            $ids[] = $member['id'];
        }
        \sort($ids);

        return $ids;
    }

    /**
     * @param list<array<string, mixed>> $operations
     *
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function atomic(array $operations): TestResponse
    {
        return $this->call('POST', '/api/operations', [], [], [], ['HTTP_ACCEPT' => self::ATOMIC, 'CONTENT_TYPE' => self::ATOMIC], (string) \json_encode(['atomic:operations' => $operations]));
    }

    /**
     * @return array{type: string, id: string}
     */
    private function member(string $id): array
    {
        return ['type' => 'fk-members', 'id' => $id];
    }

    private function idOf(object $row): string
    {
        $id = Accessor::get($row, 'id');

        return \is_scalar($id) ? (string) $id : '';
    }
}
