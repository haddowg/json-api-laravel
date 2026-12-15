<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use haddowg\JsonApi\Atomic\AtomicExtension;
use haddowg\JsonApi\Resource\Field\Accessor;
use haddowg\JsonApiLaravel\Event\BeforeMemberMoveEvent;
use haddowg\JsonApiLaravel\Event\BeforeRelationshipMutateEvent;
use haddowg\JsonApiLaravel\Event\BeforeSaveEvent;
use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\Testing\InteractsWithJsonApi;
use haddowg\JsonApiLaravel\Tests\Fixtures\MemberMove\MemberLocked;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\Test;
use Workbench\App\Models\User;

/**
 * `BeforeMemberMoveEvent` on a relation the persister reports owners for: it fires for each
 * member an add or replace gives a new parent, on every write path, before a before hook, and
 * a listener that throws refuses the write. Runs over the gate-order widgets on the in-memory
 * witness and Eloquent: widget 4 "child" is a child of widget 2, and widget 3 has no parent.
 */
abstract class MemberMoveHookConformanceTestCase extends Orchestra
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
        return [JsonApiServiceProvider::class, $this->conformanceServiceProvider()];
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
        });
    }

    #[Test]
    public function anAddCarriesTheMemberAndTheParentItLeaves(): void
    {
        $this->actingAs($this->user('admin'));

        $this->jsonApi()->withData([$this->widget('4')])->post('/api/gateWidgets/1/relationships/children')->assertSuccessful();

        $moves = $this->moves();
        self::assertCount(1, $moves);
        self::assertSame('gateWidgets', $moves[0]->type);
        self::assertSame('default', $moves[0]->serverName);
        self::assertSame('children', $moves[0]->relation->name());
        self::assertSame('1', $this->idOf($moves[0]->parent));
        self::assertSame('4', $this->idOf($moves[0]->member));
        self::assertNotNull($moves[0]->from);
        self::assertSame('2', $this->idOf($moves[0]->from));
        self::assertSame('gateWidgets', $moves[0]->fromType);
        self::assertSame('POST', $moves[0]->request->getMethod());
        // The move is gated ahead of the before hook.
        self::assertInstanceOf(BeforeMemberMoveEvent::class, $this->events[0]);
        self::assertInstanceOf(BeforeRelationshipMutateEvent::class, $this->events[1]);
    }

    #[Test]
    public function aMemberNoParentHoldsLeavesNone(): void
    {
        $this->actingAs($this->user('admin'));

        $this->jsonApi()->withData([$this->widget('3')])->post('/api/gateWidgets/1/relationships/children')->assertSuccessful();

        $moves = $this->moves();
        self::assertCount(1, $moves);
        self::assertSame('3', $this->idOf($moves[0]->member));
        self::assertNull($moves[0]->from);
        self::assertNull($moves[0]->fromType);
    }

    #[Test]
    public function aMemberTheParentHoldsAndARemoveMoveNothing(): void
    {
        $this->actingAs($this->user('admin'));

        $this->jsonApi()->withData([$this->widget('4')])->post('/api/gateWidgets/2/relationships/children')->assertSuccessful();
        $this->jsonApi()->withData([$this->widget('4')])->patch('/api/gateWidgets/2/relationships/children')->assertSuccessful();
        $this->jsonApi()->withData([$this->widget('4')])->delete('/api/gateWidgets/1/relationships/children')->assertSuccessful();

        self::assertSame([], $this->moves());
    }

    #[Test]
    public function aListenerRefusesAnAdd(): void
    {
        $this->refuseMovingTheChild();

        $this->assertLocked($this->jsonApi()->withData([$this->widget('4')])->post('/api/gateWidgets/1/relationships/children'));
        self::assertSame([], $this->hooks());
    }

    #[Test]
    public function aListenerRefusesAReplace(): void
    {
        $this->refuseMovingTheChild();

        $this->assertLocked($this->jsonApi()->withData([$this->widget('3'), $this->widget('4')])->patch('/api/gateWidgets/1/relationships/children'));
        self::assertSame([], $this->hooks());
        // Widget 3 was allowed and comes first, and is not moved either.
        self::assertSame([], $this->childrenOf('1'));
    }

    #[Test]
    public function aListenerRefusesAnUpdateNamingTheMember(): void
    {
        $this->refuseMovingTheChild();

        $response = $this->jsonApi()
            ->withResource('gateWidgets', '1', ['name' => 'renamed'], ['children' => ['data' => [$this->widget('4')]]])
            ->patch('/api/gateWidgets/1');

        $this->assertLocked($response);
        self::assertSame([], $this->hooks());
        $this->jsonApi()->get('/api/gateWidgets/1')->assertOk()->assertJsonPath('data.attributes.name', 'mine');
    }

    #[Test]
    public function aListenerRefusesACreateNamingTheMember(): void
    {
        $this->refuseMovingTheChild();

        $response = $this->jsonApi()
            ->withResource('gateWidgets', null, ['name' => 'fresh', 'owner' => 'user'], ['children' => ['data' => [$this->widget('4')]]])
            ->post('/api/gateWidgets');

        $this->assertLocked($response);
        // Nothing was stored and no hook ran.
        self::assertSame([], $this->hooks());
        $this->jsonApi()->get('/api/gateWidgets')->assertOk()->assertJsonCount(4, 'data');
    }

    #[Test]
    public function aCreateCarriesTheNewParentAndTheParentTheMemberLeaves(): void
    {
        $this->actingAs($this->user('admin'));

        $this->jsonApi()
            ->withResource('gateWidgets', null, ['name' => 'fresh', 'owner' => 'user'], ['children' => ['data' => [$this->widget('4')]]])
            ->post('/api/gateWidgets')
            ->assertCreated();

        $moves = $this->moves();
        self::assertCount(1, $moves);
        self::assertSame('4', $this->idOf($moves[0]->member));
        self::assertNotNull($moves[0]->from);
        self::assertSame('2', $this->idOf($moves[0]->from));
        self::assertInstanceOf(BeforeMemberMoveEvent::class, $this->events[0]);
    }

    #[Test]
    public function aListenerRefusesInsideAnAtomicBatch(): void
    {
        $this->refuseMovingTheChild();

        $response = $this->atomic([
            ['op' => 'update', 'ref' => ['type' => 'gateWidgets', 'id' => '1'], 'data' => ['type' => 'gateWidgets', 'id' => '1', 'attributes' => ['name' => 'renamed']]],
            ['op' => 'add', 'ref' => ['type' => 'gateWidgets', 'id' => '1', 'relationship' => 'children'], 'data' => [$this->widget('4')]],
        ]);

        $this->assertLocked($response);
        // The batch rolled back its first operation.
        $this->jsonApi()->get('/api/gateWidgets/1')->assertOk()->assertJsonPath('data.attributes.name', 'mine');
    }

    #[Test]
    public function aMoveThePolicyRefusesNeverReachesAListener(): void
    {
        // `user` may update widget 1, but neither widget 2, which holds the child, nor the child.
        $this->actingAs($this->user('user'));

        $this->jsonApi()->withData([$this->widget('4')])->post('/api/gateWidgets/1/relationships/children')->assertStatus(403);

        self::assertSame([], $this->moves());
    }

    #[Test]
    public function theRelationsMutateAbilityOnTheParentARowLeavesAllowsTheMove(): void
    {
        // `curator` may curate widget 2, which holds the child, but update neither it nor the child.
        $this->actingAs($this->user('curator'));

        $this->jsonApi()->withData([$this->widget('4')])->post('/api/gateWidgets/1/relationships/curatedChildren')->assertSuccessful();
        self::assertSame([$this->widget('4')], $this->childrenOf('1'));
        self::assertCount(1, $this->moves());
    }

    #[Test]
    public function theMutateAbilityAllowsTheMoveOnAnUpdate(): void
    {
        $this->actingAs($this->user('curator'));

        $this->jsonApi()
            ->withResource('gateWidgets', '1', [], ['curatedChildren' => ['data' => [$this->widget('4')]]])
            ->patch('/api/gateWidgets/1')
            ->assertOk();
        self::assertSame([$this->widget('4')], $this->childrenOf('1'));
    }

    #[Test]
    public function theMutateAbilityAllowsTheMoveInABatch(): void
    {
        $this->actingAs($this->user('curator'));

        $batch = $this->atomic([
            ['op' => 'add', 'ref' => ['type' => 'gateWidgets', 'id' => '1', 'relationship' => 'curatedChildren'], 'data' => [$this->widget('4')]],
        ]);
        self::assertContains($batch->getStatusCode(), [200, 204], (string) $batch->getContent());
        self::assertSame([$this->widget('4')], $this->childrenOf('1'));
    }

    #[Test]
    public function updateOnTheParentARowLeavesIsNotEnoughWhenTheRelationDeclaresAnAbility(): void
    {
        // Widget 1, which `user` owns, takes the child and a widget `user` owns.
        $this->actingAs($this->user('admin'));
        $own = $this->jsonApi()->withResource('gateWidgets', null, ['name' => 'own', 'owner' => 'user'])->post('/api/gateWidgets')->assertCreated()->json('data.id');
        self::assertIsString($own);
        $this->jsonApi()->withData([$this->widget('4'), $this->widget($own)])->post('/api/gateWidgets/1/relationships/children')->assertSuccessful();

        // `user` may curate widget 3 and update widget 1, but not curate widget 1.
        $this->actingAs($this->user('user'));
        $this->jsonApi()->withData([$this->widget('4')])->post('/api/gateWidgets/3/relationships/curatedChildren')->assertStatus(403);
        // A row the caller may update still moves.
        $this->jsonApi()->withData([$this->widget($own)])->post('/api/gateWidgets/3/relationships/curatedChildren')->assertSuccessful();

        // Widget 3 is "secret", which only an admin may read.
        $this->actingAs($this->user('admin'));
        self::assertSame([$this->widget($own)], $this->childrenOf('3'));
    }

    #[Test]
    public function aRowNoParentHoldsStillNeedsUpdateOnTheRow(): void
    {
        // Widget 3 has no parent, and `curator` may not update it.
        $this->actingAs($this->user('curator'));

        $this->jsonApi()->withData([$this->widget('3')])->post('/api/gateWidgets/1/relationships/curatedChildren')->assertStatus(403);
        self::assertSame([], $this->moves());
    }

    private function refuseMovingTheChild(): void
    {
        $this->actingAs($this->user('admin'));
        Event::listen(static function (BeforeMemberMoveEvent $event): void {
            if (Accessor::get($event->member, 'name') === 'child') {
                throw new MemberLocked();
            }
        });
    }

    /**
     * @param TestResponse<\Symfony\Component\HttpFoundation\Response> $response
     */
    private function assertLocked(TestResponse $response): void
    {
        $response->assertStatus(409)->assertJsonPath('errors.0.code', 'MEMBER_LOCKED');
        self::assertSame([['type' => 'gateWidgets', 'id' => '4']], $this->childrenOf('2'));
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
     * @return list<array{type: string, id: string}>
     */
    private function childrenOf(string $id): array
    {
        /** @var list<array{type: string, id: string}> $children */
        $children = $this->jsonApi()->get('/api/gateWidgets/' . $id . '/relationships/children')->assertOk()->json('data');

        return $children;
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
    private function widget(string $id): array
    {
        return ['type' => 'gateWidgets', 'id' => $id];
    }

    private function idOf(object $widget): string
    {
        $id = Accessor::get($widget, 'id');

        return \is_scalar($id) ? (string) $id : '';
    }

    private function user(string $name): User
    {
        return new User([
            'id' => \crc32($name),
            'name' => $name,
            'can_read' => $name !== 'reader',
            'can_write' => false,
            'is_admin' => $name === 'admin',
        ]);
    }
}
