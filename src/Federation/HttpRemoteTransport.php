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
 * A read can also start before {@see send()} asks for it ({@see StartsRemoteReadsInterface}).
 * It goes out on a curl multi handle this transport keeps, which only moves when something
 * ticks it: {@see start()} and {@see progress()} tick it without waiting, and {@see send()}
 * takes the started read for an equal request and ticks until it has answered. curl gives a
 * started read no timeout, since it would count the local work between ticks. {@see send()}
 * gives each started read its owner's `timeout` from when it starts waiting instead, and
 * cancels one that hasn't answered by then. {@see reset()} cancels the started reads no
 * {@see send()} took. Without the curl extension nothing starts early.
 *
 * A timeout or a failed connection answers status `0`; an owner's error status is answered
 * as it is, for {@see RemoteDocument::orFail()} to map.
 */
final class HttpRemoteTransport implements StartsRemoteReadsInterface
{
    /**
     * The longest {@see send()} blocks in one tick waiting for a read, in seconds.
     */
    private const float WAIT = 0.05;

    /**
     * The longest {@see send()} sleeps between ticks when it can't block in curl's select, in
     * seconds.
     */
    private const float SLEEP = 0.002;

    private ?CurlMultiHandler $handler = null;

    /**
     * The handle's select timeout, `false` when this Guzzle has none to raise, `null` until
     * {@see block()} first looks.
     */
    private \ReflectionProperty|false|null $selectTimeout = null;

    /**
     * The started reads no {@see send()} has taken yet, by request key.
     *
     * @var array<string, StartedHttpRead>
     */
    private array $started = [];

    /**
     * @param array<string, array{base_uri: string, timeout?: float|int|null, connect_timeout?: float|int|null}> $owners owner name => its base URI and timeouts in seconds
     * @param \Closure(): Factory                                                                                $http   the application's Http client factory, read per batch so `Http::fake()` applies
     * @param bool                                                                                               $raisesSelectTimeout @internal a test seam: `false` waits as a Guzzle without `selectTimeout` would
     */
    public function __construct(
        private readonly array $owners,
        private readonly \Closure $http,
        private readonly bool $raisesSelectTimeout = true,
    ) {}

    public function send(array $requests): array
    {
        if ($requests === []) {
            return [];
        }

        $waiting = \microtime(true);
        $taken = [];
        $unstarted = [];
        foreach ($requests as $index => $request) {
            $read = $this->started[self::key($request)] ?? null;
            if ($read !== null) {
                $taken[$index] = $read;
            } else {
                $unstarted[$index] = $request;
            }
        }
        foreach ($taken as $read) {
            unset($this->started[self::key($read->request)]);
        }

        $documents = [];
        if ($unstarted !== []) {
            $results = ($this->http)()->pool(function (Pool $pool) use ($unstarted): void {
                foreach ($unstarted as $index => $request) {
                    $this->configure($pool->as((string) $index), $request)->get($this->url($request));
                }
            });
            foreach ($unstarted as $index => $request) {
                $documents[$index] = self::document($request, $results[(string) $index] ?? null);
            }
        }
        if ($taken !== []) {
            $this->wait($taken, $waiting);
            foreach ($taken as $index => $read) {
                $documents[$index] = self::document($requests[$index], self::result($read->promise));
            }
        }
        \ksort($documents);

        return \array_values($documents);
    }

    public function start(array $requests): void
    {
        $handler = $this->handler();
        if ($handler === null) {
            return;
        }

        $started = false;
        foreach ($requests as $request) {
            $key = self::key($request);
            if (isset($this->started[$key])) {
                continue;
            }

            $pending = $this->configure(($this->http)()->setHandler($handler)->async(), $request);
            $timeout = $pending->getOptions()['timeout'] ?? null;
            // curl would time the read from now, through the local work between ticks, so it
            // gets no timeouts and send() keeps the owner's timeout from when it waits.
            $promise = $pending->timeout(0)->connectTimeout(0)->get($this->url($request));
            $this->started[$key] = new StartedHttpRead(
                $request,
                $promise instanceof LazyPromise ? $promise->buildPromise() : $promise,
                \is_int($timeout) || \is_float($timeout) ? (float) $timeout : 0.0,
            );
            $started = true;
        }

        if ($started) {
            $handler->tick();
        }
    }

    public function progress(): void
    {
        if ($this->started !== []) {
            $this->handler?->tick();
        }
    }

    /**
     * Cancels every started read no {@see send()} took.
     */
    public function reset(): void
    {
        foreach ($this->started as $read) {
            $read->promise->cancel();
        }
        $this->started = [];
    }

    public function __destruct()
    {
        $this->reset();
    }

    /**
     * Ticks the handle until each of `$reads` has answered or run out of its owner's timeout
     * from `$waiting`, and cancels the ones that ran out.
     *
     * @param array<int, StartedHttpRead> $reads
     */
    private function wait(array $reads, float $waiting): void
    {
        $handler = $this->handler();
        while ($handler !== null) {
            self::tick($handler);

            $now = \microtime(true);
            $wait = null;
            foreach ($reads as $read) {
                if (!self::isPending($read->promise)) {
                    continue;
                }
                $left = $read->timeout > 0 ? $waiting + $read->timeout - $now : self::WAIT;
                if ($left <= 0) {
                    // An owner that hasn't answered within its timeout didn't answer.
                    $read->promise->cancel();

                    continue;
                }
                $wait = \min($wait ?? self::WAIT, $left);
            }
            if ($wait === null) {
                return;
            }

            $this->block($handler, $wait);
        }
    }

    /**
     * What tells two requests apart: the same owner, URI and headers are the same request.
     */
    private static function key(RemoteRequest $request): string
    {
        return $request->owner . "\0" . $request->uri() . "\0" . \serialize($request->headers);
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
     * blocks in a tick, so moving reads along between steps costs no wait.
     */
    private function handler(): ?CurlMultiHandler
    {
        if ($this->handler === null && \function_exists('curl_multi_init')) {
            $this->handler = new CurlMultiHandler(['select_timeout' => 0]);
        }

        return $this->handler;
    }

    /**
     * Ticks `$handler`, blocking up to `$seconds` in curl's select until a read has something
     * to read. Guzzle takes the select timeout only in its constructor, and progress() needs it
     * at zero, so it is raised for this tick alone. A Guzzle without the private property
     * ticks and sleeps instead.
     */
    private function block(CurlMultiHandler $handler, float $seconds): void
    {
        if ($this->selectTimeout === null) {
            $this->selectTimeout = $this->raisesSelectTimeout && (new \ReflectionClass(CurlMultiHandler::class))->hasProperty('selectTimeout')
                ? new \ReflectionProperty(CurlMultiHandler::class, 'selectTimeout')
                : false;
        }

        if ($this->selectTimeout === false) {
            self::tick($handler);
            \usleep((int) (\min(self::SLEEP, $seconds) * 1_000_000));

            return;
        }

        $this->selectTimeout->setValue($handler, $seconds);
        try {
            self::tick($handler);
        } finally {
            $this->selectTimeout->setValue($handler, 0.0);
        }
    }

    private static function tick(CurlMultiHandler $handler): void
    {
        $handler->tick();
        // The Http client's own callbacks on a finished transfer run from the promise queue.
        Utils::queue()->run();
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
