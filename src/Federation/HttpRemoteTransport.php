<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Federation;

use GuzzleHttp\Handler\CurlMultiHandler;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Promise\Utils;
use haddowg\JsonApi\Remote\RemoteDocument;
use haddowg\JsonApi\Remote\RemoteRequest;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Promises\LazyPromise;
use Illuminate\Http\Client\Response;

/**
 * Sends reads to remote types' owners over HTTP with Laravel's `Http` client. Each owner
 * name maps to a base URI and its own timeouts. The reads of one {@see send()} go out
 * together through `Http::pool()`, so they run concurrently.
 *
 * A read can also start before its answer is needed ({@see StartsRemoteReadsInterface}). It
 * goes out on a curl multi handle this transport keeps, which only moves when something
 * ticks it: {@see start()} and {@see poll()} tick it without waiting, and {@see finish()}
 * ticks it until every read it waits for has answered. Without the curl extension nothing
 * starts early and every read goes through {@see send()}.
 *
 * A timeout or a failed connection answers status `0`; an owner's error status is answered
 * as it is, for {@see RemoteDocument::orFail()} to map.
 */
final class HttpRemoteTransport implements StartsRemoteReadsInterface
{
    /**
     * How long {@see finish()} sleeps between ticks while a read is still out, in microseconds.
     */
    private const int FINISH_TICK_INTERVAL = 1000;

    private ?CurlMultiHandler $handler = null;

    /**
     * @param array<string, array{base_uri: string, timeout?: float|int|null, connect_timeout?: float|int|null}> $owners owner name => its base URI and timeouts in seconds
     * @param \Closure(): Factory                                                                                $http   the application's Http client factory, read per batch so `Http::fake()` applies
     */
    public function __construct(
        private readonly array $owners,
        private readonly \Closure $http,
    ) {}

    public function send(array $requests): array
    {
        if ($requests === []) {
            return [];
        }

        $results = ($this->http)()->pool(function (Pool $pool) use ($requests): void {
            foreach ($requests as $index => $request) {
                $this->configure($pool->as((string) $index), $request)->get($this->url($request));
            }
        });

        $documents = [];
        foreach ($requests as $index => $request) {
            $documents[] = self::document($request, $results[(string) $index] ?? null);
        }

        return $documents;
    }

    public function start(RemoteRequest $request): ?StartedHttpRead
    {
        $handler = $this->handler();
        if ($handler === null) {
            return null;
        }

        $read = new StartedHttpRead($request, $this->begin($request, $handler));
        $handler->tick();

        return $read;
    }

    public function poll(): void
    {
        $this->handler?->tick();
    }

    public function finish(array $started): array
    {
        $reads = [];
        foreach ($started as $read) {
            if (!$read instanceof StartedHttpRead) {
                throw new \LogicException(\sprintf('%s::finish() takes the reads its start() returned, got %s.', self::class, \get_debug_type($read)));
            }
            $reads[] = $read;
        }

        $handler = $this->handler();
        if ($handler !== null) {
            self::tick($handler);

            // curl checks a read's timeout before it reads what arrived, so a read that timed
            // out before the server came to wait for it may have lost an answer that arrived
            // between ticks. It goes out again with its owner's full timeouts.
            foreach ($reads as $read) {
                if (!self::isPending($read->promise) && self::timedOut(self::result($read->promise))) {
                    $read->promise = $this->begin($read->request, $handler);
                }
            }

            while (self::anyPending($reads)) {
                self::tick($handler);
                if (self::anyPending($reads)) {
                    \usleep(self::FINISH_TICK_INTERVAL);
                }
            }
        }

        return \array_map(static fn(StartedHttpRead $read): RemoteDocument => self::document($read->request, self::result($read->promise)), $reads);
    }

    /**
     * Sends `$request` on `$handler` and returns the promise of its answer.
     */
    private function begin(RemoteRequest $request, CurlMultiHandler $handler): PromiseInterface
    {
        $pending = ($this->http)()->setHandler($handler)->async();
        $promise = $this->configure($pending, $request)->get($this->url($request));

        return $promise instanceof LazyPromise ? $promise->buildPromise() : $promise;
    }

    /**
     * @template TAsync of bool
     *
     * @param PendingRequest<TAsync> $pending
     *
     * @return PendingRequest<TAsync>
     */
    private function configure(PendingRequest $pending, RemoteRequest $request): PendingRequest
    {
        $owner = $this->owner($request);
        $pending = $pending->accept('application/vnd.api+json')->withHeaders($request->headers);
        if (($owner['timeout'] ?? null) !== null) {
            $pending = $pending->timeout($owner['timeout']);
        }
        if (($owner['connect_timeout'] ?? null) !== null) {
            $pending = $pending->connectTimeout($owner['connect_timeout']);
        }

        return $pending;
    }

    private function url(RemoteRequest $request): string
    {
        return \rtrim($this->owner($request)['base_uri'], '/') . $request->uri();
    }

    /**
     * The curl multi handle reads start on, or `null` without the curl extension. It never
     * blocks in a tick, so a poll between steps costs no wait.
     */
    private function handler(): ?CurlMultiHandler
    {
        if ($this->handler === null && \function_exists('curl_multi_init')) {
            $this->handler = new CurlMultiHandler(['select_timeout' => 0]);
        }

        return $this->handler;
    }

    private static function tick(CurlMultiHandler $handler): void
    {
        $handler->tick();
        // The Http client's own callbacks on a finished transfer run from the promise queue.
        Utils::queue()->run();
    }

    /**
     * @param list<StartedHttpRead> $reads
     */
    private static function anyPending(array $reads): bool
    {
        foreach ($reads as $read) {
            if (self::isPending($read->promise)) {
                return true;
            }
        }

        return false;
    }

    private static function isPending(PromiseInterface $promise): bool
    {
        return $promise->getState() === PromiseInterface::PENDING;
    }

    /**
     * What a settled `$promise` resolved to: a response, or the failure the Http client
     * answers for a failed connection.
     */
    private static function result(PromiseInterface $promise): mixed
    {
        try {
            return $promise->wait();
        } catch (\Throwable $failure) {
            return $failure;
        }
    }

    /**
     * Whether `$result` is curl's timeout (`CURLE_OPERATION_TIMEDOUT`), which both Guzzle and
     * the Http client report in the message.
     */
    private static function timedOut(mixed $result): bool
    {
        return $result instanceof \Throwable && \str_contains($result->getMessage(), 'cURL error 28:');
    }

    private static function document(RemoteRequest $request, mixed $result): RemoteDocument
    {
        return $result instanceof Response
            ? RemoteDocument::fromJson($request, $result->status(), $result->body())
            : new RemoteDocument($request, 0);
    }

    /**
     * @return array{base_uri: string, timeout?: float|int|null, connect_timeout?: float|int|null}
     */
    private function owner(RemoteRequest $request): array
    {
        return $this->owners[$request->owner] ?? throw new \LogicException(\sprintf(
            'No base URI is configured for the owner "%s". Add it under jsonapi.federation.owners.',
            $request->owner,
        ));
    }
}
