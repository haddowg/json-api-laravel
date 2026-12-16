<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Conformance;

use haddowg\JsonApi\Atomic\AtomicExtension;
use haddowg\JsonApiLaravel\Event\BeforeMemberMoveEvent;
use haddowg\JsonApiLaravel\JsonApiServiceProvider;
use haddowg\JsonApiLaravel\OpenApi\DocumentFactory;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Orchestra\Testbench\TestCase as Orchestra;
use PHPUnit\Framework\Attributes\Test;

/**
 * A write that would give a book a new shelf is refused with `MEMBER_MOVE_PROHIBITED` when
 * the book's own to-one to its shelf refuses replacement, on every write path, naming each
 * such book at its place in the linkage. Shelves 1 and 2 are seeded: books 1 and 2 are on
 * shelf 1, book 3 on none and book 4 on shelf 2, and shelf 1 lends and features book 1.
 * Runs on the in-memory witness and Eloquent, as the Symfony bundle's suite does.
 */
abstract class MemberMoveRuleConformanceTestCase extends Orchestra
{
    public const string MEDIA_TYPE = 'application/vnd.api+json';

    protected const string CODE = 'MEMBER_MOVE_PROHIBITED';

    private const string ATOMIC = 'application/vnd.api+json; ext="' . AtomicExtension::URI . '"';

    /**
     * @var list<BeforeMemberMoveEvent>
     */
    private array $moves = [];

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
    }

    protected function seedConformanceData(): void {}

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedConformanceData();

        Event::listen(function (BeforeMemberMoveEvent $event): void {
            $this->moves[] = $event;
        });
    }

    #[Test]
    public function anAddNamesEveryMemberThatMayNotMove(): void
    {
        // Book 1 sits on shelf 1 and book 3 on none; shelf 2 already holds book 4.
        $response = $this->send('POST', '/api/mr-shelves/2/relationships/books', ['data' => [$this->book('1'), $this->book('4'), $this->book('3')]]);

        $response->assertForbidden();
        // The same bytes the other adapter answers.
        self::assertSame(
            '{"errors":[{"status":"403","code":"MEMBER_MOVE_PROHIBITED","title":"Moving a member is prohibited","detail":"Resource \'mr-books\' with id \'1\' cannot be moved into relationship \'books\'!","source":{"pointer":"\\/data\\/0"}},'
            . '{"status":"403","code":"MEMBER_MOVE_PROHIBITED","title":"Moving a member is prohibited","detail":"Resource \'mr-books\' with id \'3\' cannot be moved into relationship \'books\'!","source":{"pointer":"\\/data\\/2"}}],"jsonapi":{"version":"1.1"}}',
            $response->getContent(),
        );
        // The rule runs ahead of the move hook, and nothing moved.
        self::assertSame([], $this->moves);
        self::assertSame(['1', '2'], $this->members('1', 'books'));
        self::assertSame(['4'], $this->members('2', 'books'));
    }

    #[Test]
    public function aReplaceIsRefusedForTheMemberItWouldTake(): void
    {
        $response = $this->send('PATCH', '/api/mr-shelves/2/relationships/books', ['data' => [$this->book('4'), $this->book('2')]]);

        $response->assertForbidden();
        self::assertSame([[self::CODE, '/data/1']], $this->errors($response));
        self::assertSame(['1', '2'], $this->members('1', 'books'));
    }

    #[Test]
    public function aMemberTheParentHoldsAndARemoveAreNotMoves(): void
    {
        $this->send('PATCH', '/api/mr-shelves/2/relationships/books', ['data' => [$this->book('4')]])->assertOk();
        $this->send('POST', '/api/mr-shelves/2/relationships/books', ['data' => [$this->book('4')]])->assertOk();
        // Removing a member of another shelf changes nothing and is not refused.
        $this->send('DELETE', '/api/mr-shelves/2/relationships/books', ['data' => [$this->book('1')]])->assertOk();
        self::assertSame(['1', '2'], $this->members('1', 'books'));
    }

    #[Test]
    public function anUpdateNamingTheMemberIsRefused(): void
    {
        $response = $this->send('PATCH', '/api/mr-shelves/2', ['data' => [
            'type' => 'mr-shelves',
            'id' => '2',
            'attributes' => ['name' => 'Renamed'],
            'relationships' => ['books' => ['data' => [$this->book('4'), $this->book('1'), $this->book('2')]]],
        ]]);

        $response->assertForbidden();
        self::assertSame(
            [[self::CODE, '/data/relationships/books/data/1'], [self::CODE, '/data/relationships/books/data/2']],
            $this->errors($response),
        );
        $this->get('/api/mr-shelves/2', ['Accept' => self::MEDIA_TYPE])->assertOk()->assertJsonPath('data.attributes.name', 'Blue');
    }

    #[Test]
    public function aCreateNamingTheMemberIsRefused(): void
    {
        $response = $this->send('POST', '/api/mr-shelves', ['data' => [
            'type' => 'mr-shelves',
            'attributes' => ['name' => 'Green'],
            'relationships' => ['books' => ['data' => [$this->book('3')]]],
        ]]);

        $response->assertForbidden();
        self::assertSame([[self::CODE, '/data/relationships/books/data/0']], $this->errors($response));
        $this->get('/api/mr-shelves', ['Accept' => self::MEDIA_TYPE])->assertOk()->assertJsonCount(2, 'data');
    }

    #[Test]
    public function aPredicateIsAskedAboutTheRequest(): void
    {
        $locked = $this->send('POST', '/api/mr-shelves/2/relationships/loans', ['data' => [$this->book('1')]], ['HTTP_X_LOCKED' => '1']);
        $locked->assertForbidden();
        self::assertSame([[self::CODE, '/data/0']], $this->errors($locked));
        self::assertSame(['1'], $this->members('1', 'loans'));

        $this->send('POST', '/api/mr-shelves/2/relationships/loans', ['data' => [$this->book('1')]])->assertOk();
        self::assertSame(['1'], $this->members('2', 'loans'));
        self::assertCount(1, $this->moves);
    }

    #[Test]
    public function aToOneWrittenThroughAForeignKeyIsRefusedAtItsLinkage(): void
    {
        $endpoint = $this->send('PATCH', '/api/mr-shelves/2/relationships/featured', ['data' => $this->book('1')]);
        $endpoint->assertForbidden();
        self::assertSame([[self::CODE, '/data']], $this->errors($endpoint));

        $update = $this->send('PATCH', '/api/mr-shelves/2', ['data' => ['type' => 'mr-shelves', 'id' => '2', 'relationships' => ['featured' => ['data' => $this->book('3')]]]]);
        $update->assertForbidden();
        self::assertSame([[self::CODE, '/data/relationships/featured/data']], $this->errors($update));

        $this->get('/api/mr-shelves/1/relationships/featured', ['Accept' => self::MEDIA_TYPE])->assertOk()->assertJsonPath('data', $this->book('1'));
    }

    #[Test]
    public function anAtomicBatchPointsAtTheOperation(): void
    {
        $response = $this->atomic([
            ['op' => 'update', 'ref' => ['type' => 'mr-shelves', 'id' => '2'], 'data' => ['type' => 'mr-shelves', 'id' => '2', 'attributes' => ['name' => 'Renamed']]],
            ['op' => 'add', 'ref' => ['type' => 'mr-shelves', 'id' => '2', 'relationship' => 'books'], 'data' => [$this->book('4'), $this->book('1')]],
        ]);
        $response->assertForbidden();
        self::assertSame([[self::CODE, '/atomic:operations/1/data/1']], $this->errors($response));
        // The batch rolled back its first operation.
        $this->get('/api/mr-shelves/2', ['Accept' => self::MEDIA_TYPE])->assertOk()->assertJsonPath('data.attributes.name', 'Blue');

        $response = $this->atomic([
            ['op' => 'update', 'ref' => ['type' => 'mr-shelves', 'id' => '2'], 'data' => ['type' => 'mr-shelves', 'id' => '2', 'relationships' => ['books' => ['data' => [$this->book('1')]]]]],
        ]);
        $response->assertForbidden();
        self::assertSame([[self::CODE, '/atomic:operations/0/data/relationships/books/data/0']], $this->errors($response));
    }

    #[Test]
    public function aMemberCreatedEarlierInABatchHasNoParentAndMayNotBeAdded(): void
    {
        $response = $this->atomic([
            ['op' => 'add', 'data' => ['type' => 'mr-books', 'lid' => 'new', 'attributes' => ['title' => 'Five']]],
            ['op' => 'add', 'ref' => ['type' => 'mr-shelves', 'id' => '2', 'relationship' => 'books'], 'data' => [['type' => 'mr-books', 'lid' => 'new']]],
        ]);

        $response->assertForbidden();
        self::assertSame([[self::CODE, '/atomic:operations/1/data/0']], $this->errors($response));
        $this->get('/api/mr-books', ['Accept' => self::MEDIA_TYPE])->assertOk()->assertJsonCount(4, 'data');
    }

    #[Test]
    public function aMembersOwnCreateStillSetsItsParent(): void
    {
        $this->atomic([
            ['op' => 'add', 'data' => ['type' => 'mr-books', 'attributes' => ['title' => 'Five'], 'relationships' => ['shelf' => ['data' => ['type' => 'mr-shelves', 'id' => '2']]]]],
        ])->assertOk();
        self::assertSame(['4', '5'], $this->members('2', 'books'));

        $this->send('POST', '/api/mr-books', ['data' => ['type' => 'mr-books', 'attributes' => ['title' => 'Six'], 'relationships' => ['shelf' => ['data' => ['type' => 'mr-shelves', 'id' => '2']]]]])->assertCreated();
        self::assertSame(['4', '5', '6'], $this->members('2', 'books'));
    }

    #[Test]
    public function theDocumentOffersTheCodeOnTheOperationsThatCanMoveAMember(): void
    {
        $documents = $this->app?->make(DocumentFactory::class);
        self::assertInstanceOf(DocumentFactory::class, $documents);
        /** @var array<string, mixed> $document */
        $document = \json_decode($documents->forServer('default')->toJsonString(), true, 512, \JSON_THROW_ON_ERROR);

        $offering = [];
        foreach ((array) ($document['paths'] ?? []) as $path => $operations) {
            foreach ((array) $operations as $method => $operation) {
                if (\str_contains((string) \json_encode($operation), self::CODE)) {
                    $offering[] = \strtoupper((string) $method) . ' ' . $path;
                }
            }
        }
        \sort($offering);

        $expected = [
            'PATCH /mr-shelves/{id}',
            'PATCH /mr-shelves/{id}/relationships/books',
            'PATCH /mr-shelves/{id}/relationships/featured',
            'PATCH /mr-shelves/{id}/relationships/loans',
            'POST /mr-shelves',
            'POST /mr-shelves/{id}/relationships/books',
            'POST /mr-shelves/{id}/relationships/loans',
            'POST /operations',
            ...$this->alsoOffering(),
        ];
        \sort($expected);

        self::assertSame($expected, $offering);
    }

    /**
     * The operations of relations only this wiring has.
     *
     * @return list<string>
     */
    protected function alsoOffering(): array
    {
        return [];
    }

    /**
     * @return list<string>
     */
    protected function members(string $shelf, string $relation): array
    {
        $members = $this->get('/api/mr-shelves/' . $shelf . '/relationships/' . $relation, ['Accept' => self::MEDIA_TYPE])->assertOk()->json('data');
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
     * @param TestResponse<\Symfony\Component\HttpFoundation\Response> $response
     *
     * @return list<array{0: mixed, 1: mixed}>
     */
    protected function errors(TestResponse $response): array
    {
        $errors = $response->json('errors');
        self::assertIsArray($errors);

        $out = [];
        foreach ($errors as $error) {
            self::assertIsArray($error);
            $source = $error['source'] ?? null;
            $out[] = [$error['code'] ?? null, \is_array($source) ? ($source['pointer'] ?? null) : null];
        }

        return $out;
    }

    /**
     * @return array{type: string, id: string}
     */
    protected function book(string $id): array
    {
        return ['type' => 'mr-books', 'id' => $id];
    }

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $server
     *
     * @return TestResponse<\Symfony\Component\HttpFoundation\Response>
     */
    protected function send(string $method, string $uri, array $body, array $server = []): TestResponse
    {
        return $this->call($method, $uri, [], [], [], $server + ['HTTP_ACCEPT' => self::MEDIA_TYPE, 'CONTENT_TYPE' => self::MEDIA_TYPE], (string) \json_encode($body));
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
}
