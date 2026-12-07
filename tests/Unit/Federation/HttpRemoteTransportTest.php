<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Unit\Federation;

use haddowg\JsonApi\Exception\AuthenticationRequired;
use haddowg\JsonApi\Exception\RemoteContractMismatch;
use haddowg\JsonApi\Exception\RemoteUnavailable;
use haddowg\JsonApi\Remote\FederationContext;
use haddowg\JsonApi\Remote\RemoteRequest;
use haddowg\JsonApi\Remote\RemoteTypeDescriptor;
use haddowg\JsonApiLaravel\Federation\HttpRemoteTransport;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Orchestra\Testbench\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * @internal
 */
#[CoversClass(HttpRemoteTransport::class)]
final class HttpRemoteTransportTest extends TestCase
{
    /**
     * @var list<array{request: Request, options: array<string, mixed>}>
     */
    private array $sent = [];

    private int $pools = 0;

    #[Test]
    public function a_read_is_a_get_under_the_owners_base_uri_with_the_forwarded_headers(): void
    {
        $this->fake(static fn(): mixed => Http::response(['data' => [['type' => 'contacts', 'id' => 'c1']]]));

        [$document] = $this->transport()->send([RemoteRequest::collection(self::contacts(), ['id' => ['c1']], context: FederationContext::of(['Authorization' => 'Bearer caller', 'traceparent' => '00-a-b-01']))]);

        self::assertSame(200, $document->status);
        self::assertSame('c1', $document->resources()[0]->id());
        $request = $this->sent[0]['request'];
        self::assertSame('GET', $request->method());
        self::assertSame('https://crm.internal/api/contacts?filter%5Bid%5D=c1', $request->url());
        self::assertSame(['Bearer caller'], $request->header('Authorization'));
        self::assertSame(['00-a-b-01'], $request->header('traceparent'));
        self::assertSame(['application/vnd.api+json'], $request->header('Accept'));
    }

    #[Test]
    public function each_owner_has_its_own_timeouts(): void
    {
        $this->fake(static fn(): mixed => Http::response(['data' => []]));

        $this->transport()->send([
            new RemoteRequest('crm', '/contacts'),
            new RemoteRequest('erp', '/invoices'),
        ]);

        self::assertSame(2.5, $this->sent[0]['options']['timeout'] ?? null);
        self::assertSame(1.5, $this->sent[0]['options']['connect_timeout'] ?? null);
        self::assertSame('https://erp.internal/invoices', $this->sent[1]['request']->url());
        self::assertNotSame(2.5, $this->sent[1]['options']['timeout'] ?? null, 'erp keeps the client default');
    }

    #[Test]
    public function a_failed_owner_fails_closed(): void
    {
        $answers = [
            Http::response('', 503),
            Http::failedConnection('Connection timed out'),
            Http::response(['errors' => [['status' => '401']]], 401),
            Http::response(['errors' => [['status' => '400', 'code' => 'FILTERING_UNRECOGNIZED']]], 400),
        ];
        $this->fake(static function () use (&$answers): mixed {
            return \array_shift($answers);
        });

        $documents = $this->transport()->send(\array_fill(0, 4, new RemoteRequest('crm', '/contacts', includePath: 'contacts')));

        self::assertSame([503, 0, 401, 400], \array_map(static fn($document): int => $document->status, $documents));
        foreach ([RemoteUnavailable::class, RemoteUnavailable::class, AuthenticationRequired::class, RemoteContractMismatch::class] as $index => $failure) {
            try {
                $documents[$index]->orFail();
                self::fail('The read failed.');
            } catch (\Exception $exception) {
                self::assertInstanceOf($failure, $exception);
            }
        }
    }

    #[Test]
    public function the_reads_of_one_send_go_out_in_one_pool_in_order(): void
    {
        $this->fake(static fn(Request $request): mixed => Http::response(['data' => [['type' => 'contacts', 'id' => \basename((string) \parse_url($request->url(), \PHP_URL_PATH))]]]));

        $documents = $this->transport()->send([new RemoteRequest('crm', '/a'), new RemoteRequest('crm', '/b'), new RemoteRequest('erp', '/c')]);

        self::assertSame(1, $this->pools);
        self::assertCount(3, $this->sent);
        self::assertSame(['a', 'b', 'c'], \array_map(static fn($document): string => $document->resources()[0]->id(), $documents));
    }

    #[Test]
    public function a_send_takes_the_started_read_of_an_equal_request(): void
    {
        $this->fake(static fn(Request $request): mixed => Http::response(['data' => [['type' => 'contacts', 'id' => \basename((string) \parse_url($request->url(), \PHP_URL_PATH))]]]));
        $transport = $this->transport();

        $transport->start([new RemoteRequest('crm', '/a', headers: ['Authorization' => 'Bearer caller']), new RemoteRequest('erp', '/c')]);
        $transport->start([new RemoteRequest('crm', '/a', headers: ['Authorization' => 'Bearer caller'])]);
        self::assertCount(2, $this->sent, 'each read is sent as it starts, once');
        $transport->progress();

        $documents = $transport->send([new RemoteRequest('erp', '/c'), new RemoteRequest('crm', '/b'), new RemoteRequest('crm', '/a', headers: ['Authorization' => 'Bearer caller'])]);

        self::assertSame(['c', 'b', 'a'], \array_map(static fn($document): string => $document->resources()[0]->id(), $documents));
        self::assertCount(3, $this->sent, 'only the read nothing started is sent');
        self::assertSame('https://crm.internal/api/a', $this->sent[0]['request']->url());
        self::assertSame(['Bearer caller'], $this->sent[0]['request']->header('Authorization'));
        self::assertSame(['application/vnd.api+json'], $this->sent[0]['request']->header('Accept'));
        self::assertSame(0, $this->sent[0]['options']['timeout'] ?? null, 'the transport keeps the timeout itself');
        self::assertSame(0, $this->sent[0]['options']['connect_timeout'] ?? null);
        self::assertSame(2.5, $this->sent[2]['options']['timeout'] ?? null, 'a read sent at once keeps the owner\'s timeouts');

        $transport->send([new RemoteRequest('erp', '/c')]);
        self::assertCount(4, $this->sent, 'a send takes a started read once');
    }

    #[Test]
    #[TestWith([true], 'blocking in select')]
    #[TestWith([false], 'without a select timeout to raise')]
    public function a_started_read_not_answered_within_its_timeout_of_the_send_is_cancelled(bool $raisesSelectTimeout): void
    {
        // A local socket nobody accepts on: the connection completes and the read is never answered.
        $owner = \stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($owner);
        $transport = $this->realTransport('http://' . \stream_socket_get_name($owner, false), 0.2, $raisesSelectTimeout);

        $transport->start([new RemoteRequest('crm', '/contacts')]);
        \usleep(300_000);
        $start = \microtime(true);
        [$document] = $transport->send([new RemoteRequest('crm', '/contacts')]);
        $elapsed = \microtime(true) - $start;
        \fclose($owner);

        self::assertSame(0, $document->status);
        self::assertGreaterThanOrEqual(0.19, $elapsed, 'the timeout runs from when the send waits');
        self::assertLessThan(1.0, $elapsed);
    }

    #[Test]
    #[TestWith([true], 'blocking in select')]
    #[TestWith([false], 'without a select timeout to raise')]
    public function a_started_read_an_owner_answers_is_answered(bool $raisesSelectTimeout): void
    {
        $owner = \proc_open(
            [\PHP_BINARY, '-S', $address = self::freeAddress(), \dirname(__DIR__, 2) . '/Fixtures/FederatedLeads/owner-server.php'],
            [['file', '/dev/null', 'r'], ['file', '/dev/null', 'w'], ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['OWNER_DELAY_MS' => '100'],
        );
        self::assertIsResource($owner);
        try {
            self::awaitListening($address);
            $transport = $this->realTransport('http://' . $address, 2.0, $raisesSelectTimeout);

            $transport->start([new RemoteRequest('crm', '/campaigns', ['filter[id]' => 'c1'])]);
            [$document] = $transport->send([new RemoteRequest('crm', '/campaigns', ['filter[id]' => 'c1'])]);

            self::assertSame(200, $document->status);
            self::assertSame('c1', $document->resources()[0]->id());
        } finally {
            \proc_terminate($owner);
            \proc_close($owner);
        }
    }

    #[Test]
    public function a_reset_drops_the_started_reads_no_send_took(): void
    {
        $this->fake(static fn(): mixed => Http::response(['data' => []]));
        $transport = $this->transport();

        $transport->start([new RemoteRequest('crm', '/contacts')]);
        $transport->reset();
        $transport->send([new RemoteRequest('crm', '/contacts')]);

        self::assertCount(2, $this->sent, 'the send no longer finds the started read');
    }

    #[Test]
    public function a_started_read_whose_connection_failed_answers_no_document(): void
    {
        $this->fake(static fn(): mixed => Http::failedConnection());
        $transport = $this->transport();

        $transport->start([new RemoteRequest('crm', '/contacts')]);
        [$document] = $transport->send([new RemoteRequest('crm', '/contacts')]);

        self::assertCount(1, $this->sent);
        self::assertSame(0, $document->status);
    }

    /**
     * @param \Closure(Request, array<string, mixed>): mixed $answer
     */
    private function fake(\Closure $answer): void
    {
        Http::fake(function (Request $request, array $options) use ($answer): mixed {
            $this->sent[] = ['request' => $request, 'options' => $options];

            return $answer($request, $options);
        });
    }

    private function transport(): HttpRemoteTransport
    {
        return new HttpRemoteTransport([
            'crm' => ['base_uri' => 'https://crm.internal/api/', 'timeout' => 2.5, 'connect_timeout' => 1.5],
            'erp' => ['base_uri' => 'https://erp.internal'],
        ], function (): Factory {
            $http = Http::getFacadeRoot();
            \assert($http instanceof Factory);
            ++$this->pools;

            return $http;
        });
    }

    private function realTransport(string $baseUri, float $timeout, bool $raisesSelectTimeout): HttpRemoteTransport
    {
        return new HttpRemoteTransport(['crm' => ['base_uri' => $baseUri, 'timeout' => $timeout]], static function (): Factory {
            $http = Http::getFacadeRoot();
            \assert($http instanceof Factory);

            return $http;
        }, $raisesSelectTimeout);
    }

    private static function freeAddress(): string
    {
        $probe = \stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($probe);
        $address = (string) \stream_socket_get_name($probe, false);
        \fclose($probe);

        return $address;
    }

    private static function awaitListening(string $address): void
    {
        $deadline = \microtime(true) + 5;
        while (\microtime(true) < $deadline) {
            $connection = @\stream_socket_client('tcp://' . $address, $errno, $error, 0.1);
            if ($connection !== false) {
                \fclose($connection);

                return;
            }
            \usleep(20_000);
        }

        self::fail('The owner on ' . $address . ' did not start.');
    }

    private static function contacts(): RemoteTypeDescriptor
    {
        return new RemoteTypeDescriptor('contacts', 'crm', idFilter: 'id', listFilters: ['id']);
    }
}
