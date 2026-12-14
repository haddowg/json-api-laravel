<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use haddowg\JsonApi\Resource\Field\Accessor;
use haddowg\JsonApiLaravel\Event\BeforeUpdateEvent;
use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Workbench\App\Positioned\QueueResource;

/**
 * The checks that run after a write applies a declared `MorphToMany`'s link rows see the rows
 * it wrote, while the database still holds them as they were: nothing reaches it until the
 * before-update hooks, or on the relationship endpoint the relation's mutate ability, have run.
 * Queue 1's `mix` and `looseMix` rows hold songs 1, 2 and 3 at positions 0 to 2, each position
 * unique per queue in storage.
 *
 * Each provider says what storage holds at the check; the in-memory witness keeps no copy
 * apart from the models, so it reports nothing.
 */
#[Group('spec:crud')]
abstract class WriteOrderConformanceTestCase extends Orchestra
{
    public const string MEDIA_TYPE = 'application/vnd.api+json';

    protected const array STORED = ['1' => 0, '2' => 1, '3' => 2];

    /**
     * What each check saw, as its name and `mix`, `looseMix` and `stored`, in the order they ran.
     *
     * @var list<array{0: string, 1: array<string, mixed>}>
     */
    private array $seen = [];

    /**
     * @return class-string
     */
    abstract protected function conformanceServiceProvider(): string;

    /**
     * What storage holds for queue 1's `mix` and `looseMix` rows, each as song id to position
     * in position order, or `null` when the store keeps nothing apart from the models.
     *
     * @return array<string, array<array-key, int|null>>|null
     */
    abstract protected function stored(): ?array;

    /**
     * @param array<string, array<array-key, int|null>> $expected
     */
    abstract protected function assertStoredAsBefore(array $expected, mixed $actual): void;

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
        $config->set('jsonapi.base_uri', 'http://localhost/api');
        $config->set('jsonapi.atomic_operations.enabled', true);
    }

    protected function seedConformanceData(): void {}

    protected function setUp(): void
    {
        QueueResource::$mixAbility = null;
        parent::setUp();
        $this->seedConformanceData();
        $this->seen = [];
        Event::listen(BeforeUpdateEvent::class, function (BeforeUpdateEvent $event): void {
            $this->record('update', $event->entity);
        });
    }

    protected function tearDown(): void
    {
        QueueResource::$mixAbility = null;
        parent::tearDown();
    }

    #[Test]
    public function anUpdateHookSeesLinkRowsWrittenButNotYetStored(): void
    {
        // Drops song 2, moves songs 3 and 1, and adds song 4 at the position song 1 holds.
        $this->write('PATCH', '/api/queues/1', ['data' => ['type' => 'queues', 'id' => '1', 'relationships' => ['mix' => $this->linkage(['4', '3', '1'])]]], 200);

        $seen = $this->seenAt('update');
        self::assertSame(['4' => 0, '3' => 1, '1' => 2], $seen['mix']);
        $this->assertStoredAsBefore(['mix' => self::STORED], $seen['stored']);

        self::assertSame(['4', '3', '1'], $this->ids('mix'));
    }

    #[Test]
    public function anUpdateHookSeesAReorderWrittenButNotYetStored(): void
    {
        $this->write('PATCH', '/api/queues/1', ['data' => ['type' => 'queues', 'id' => '1', 'relationships' => ['mix' => $this->linkage(['3', '1', '2'])]]], 200);

        $seen = $this->seenAt('update');
        self::assertSame(['3' => 0, '1' => 1, '2' => 2], $seen['mix']);
        $this->assertStoredAsBefore(['mix' => self::STORED], $seen['stored']);

        self::assertSame(['3', '1', '2'], $this->ids('mix'));
    }

    #[Test]
    public function anUpdateHookSeesAFillHooksFinalPositionsNotYetStored(): void
    {
        $this->write('PATCH', '/api/queues/1', ['data' => ['type' => 'queues', 'id' => '1', 'relationships' => ['looseMix' => $this->linkage(['3', '1', '2'])]]], 200);

        $seen = $this->seenAt('update');
        self::assertSame(['3' => 0, '1' => 1, '2' => 2], $seen['looseMix']);
        $this->assertStoredAsBefore(['looseMix' => self::STORED], $seen['stored']);

        self::assertSame(['3', '1', '2'], $this->ids('looseMix'));
    }

    #[Test]
    public function anUpdateHookSeesAPositionedHasManyReorderNotYetStored(): void
    {
        $this->write('PATCH', '/api/queues/1', ['data' => ['type' => 'queues', 'id' => '1', 'relationships' => ['songs' => $this->linkage(['3', '1', '2'])]]], 200);

        $seen = $this->seenAt('update');
        self::assertSame(['3' => 0, '1' => 1, '2' => 2], $seen['songs']);
        $this->assertStoredAsBefore(['songs' => self::STORED], $seen['stored']);

        self::assertSame(['3', '1', '2'], $this->ids('songs'));
    }

    #[Test]
    public function theRelationshipEndpointsMutateCheckSeesTheRowsBeforeTheyAreStored(): void
    {
        QueueResource::$mixAbility = 'reorderMix';
        Gate::define('reorderMix', function (?Authenticatable $user, mixed $queue): bool {
            \assert(\is_object($queue));
            $this->record('gate', $queue);

            return true;
        });

        $this->write('PATCH', '/api/queues/1/relationships/mix', $this->linkage(['4', '3', '1']), 200);

        // The ability is asked before the write applies and again on the changed parent; both
        // times storage holds the rows as they were.
        $seen = $this->seen;
        self::assertSame(['gate', 'gate'], \array_column($seen, 0));
        self::assertSame(['4' => 0, '3' => 1, '1' => 2], $seen[1][1]['mix']);
        $this->assertStoredAsBefore(['mix' => self::STORED], $seen[0][1]['stored']);
        $this->assertStoredAsBefore(['mix' => self::STORED], $seen[1][1]['stored']);

        self::assertSame(['4', '3', '1'], $this->ids('mix'));
    }

    #[Test]
    public function aRefusedWriteLeavesNoLinkRowsForTheNextOne(): void
    {
        $refuse = true;
        Event::listen(BeforeUpdateEvent::class, static function () use (&$refuse): void {
            if ($refuse) {
                $refuse = false;

                throw new AccessDeniedHttpException('Refused by the test.');
            }
        });

        $this->write('PATCH', '/api/queues/1', ['data' => ['type' => 'queues', 'id' => '1', 'relationships' => ['mix' => $this->linkage(['4', '3', '1'])]]], 403);
        $refused = $this->ids('mix');
        self::assertSame(['1', '2', '3'], $refused);

        $this->write('PATCH', '/api/queues/1', ['data' => ['type' => 'queues', 'id' => '1', 'attributes' => ['name' => 'Renamed']]], 200);
        $next = $this->ids('mix');
        self::assertSame(['1', '2', '3'], $next);
    }

    #[Test]
    public function aLaterOperationInABatchReadsTheLinkRowsAnEarlierOneWrote(): void
    {
        $ext = 'application/vnd.api+json; ext="https://jsonapi.org/ext/atomic"';
        $response = $this->call('POST', '/api/operations', [], [], [], ['HTTP_ACCEPT' => $ext, 'CONTENT_TYPE' => $ext], \json_encode(['atomic:operations' => [
            ['op' => 'update', 'ref' => ['type' => 'queues', 'id' => '1', 'relationship' => 'mix'], 'data' => $this->linkage(['4', '3', '1'])['data']],
            ['op' => 'update', 'ref' => ['type' => 'queues', 'id' => '1'], 'data' => ['type' => 'queues', 'id' => '1', 'attributes' => ['name' => 'Renamed']]],
        ]], \JSON_THROW_ON_ERROR));
        self::assertContains($response->getStatusCode(), [200, 204], (string) $response->getContent());

        // The second operation's hook reads what the first wrote.
        $seen = $this->seenAt('update');
        self::assertSame(['4' => 0, '3' => 1, '1' => 2], $seen['mix']);
        $this->assertStoredAsBefore(['mix' => ['4' => 0, '3' => 1, '1' => 2]], $seen['stored']);

        self::assertSame(['4', '3', '1'], $this->ids('mix'));
    }

    private function record(string $check, object $queue): void
    {
        $this->seen[] = [$check, [
            'mix' => self::positions(Accessor::get($queue, 'mixRows')),
            'looseMix' => self::positions(Accessor::get($queue, 'looseMixRows')),
            'songs' => self::positions(Accessor::get($queue, 'songs'), 'id', 'slot'),
            'stored' => $this->stored(),
        ]];
    }

    /**
     * What the last run of `$check` saw.
     *
     * @return array<string, mixed>
     */
    private function seenAt(string $check): array
    {
        $seen = null;
        foreach ($this->seen as [$name, $read]) {
            if ($name === $check) {
                $seen = $read;
            }
        }
        self::assertIsArray($seen, \sprintf('No %s check ran.', $check));

        return $seen;
    }

    /**
     * Each row's song id to its position, in position order.
     *
     * @return array<array-key, int|null>
     */
    private static function positions(mixed $rows, string $key = 'song_id', string $column = 'position'): array
    {
        self::assertIsIterable($rows);
        $positions = [];
        foreach ($rows as $row) {
            self::assertIsObject($row);
            $song = Accessor::get($row, $key);
            $position = Accessor::get($row, $column);
            self::assertTrue(\is_scalar($song));
            $positions[(string) $song] = \is_numeric($position) ? (int) $position : null;
        }
        \asort($positions);

        return $positions;
    }

    /**
     * The ids of queue 1's `$relation`, as its relationship endpoint lists them.
     *
     * @return list<string>
     */
    private function ids(string $relation): array
    {
        $response = $this->get('/api/queues/1/relationships/' . $relation, ['Accept' => self::MEDIA_TYPE]);
        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        $data = $response->json('data');
        self::assertIsArray($data);

        return \array_values(\array_map(static fn(mixed $member): string => \is_array($member) && \is_string($member['id'] ?? null) ? $member['id'] : '', $data));
    }

    /**
     * @param list<string> $ids
     *
     * @return array{data: list<array{type: string, id: string}>}
     */
    private function linkage(array $ids): array
    {
        return ['data' => \array_map(static fn(string $id): array => ['type' => 'songs', 'id' => $id], $ids)];
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    private function write(string $method, string $uri, array $document, int $status): TestResponse
    {
        $response = $this->json($method, $uri, $document, ['Accept' => self::MEDIA_TYPE, 'CONTENT_TYPE' => self::MEDIA_TYPE]);
        self::assertSame($status, $response->getStatusCode(), (string) $response->getContent());

        return $response;
    }
}
