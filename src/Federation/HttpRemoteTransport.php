<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Federation;

use haddowg\JsonApi\Remote\RemoteDocument;
use haddowg\JsonApi\Remote\RemoteRequest;
use haddowg\JsonApi\Remote\RemoteTransportInterface;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;

/**
 * Sends reads to remote types' owners over HTTP with Laravel's `Http` client. Each owner
 * name maps to a base URI and its own timeouts. The reads of one {@see send()} go out
 * together through `Http::pool()`, so they run concurrently.
 *
 * A timeout or a failed connection answers status `0`; an owner's error status is answered
 * as it is, for {@see RemoteDocument::orFail()} to map.
 */
final class HttpRemoteTransport implements RemoteTransportInterface
{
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

        $urls = [];
        foreach ($requests as $index => $request) {
            $urls[$index] = \rtrim($this->owner($request)['base_uri'], '/') . $request->uri();
        }

        $results = ($this->http)()->pool(function (Pool $pool) use ($requests, $urls): void {
            foreach ($requests as $index => $request) {
                $owner = $this->owner($request);
                $pending = $pool->as((string) $index)
                    ->accept('application/vnd.api+json')
                    ->withHeaders($request->headers);
                if (($owner['timeout'] ?? null) !== null) {
                    $pending = $pending->timeout($owner['timeout']);
                }
                if (($owner['connect_timeout'] ?? null) !== null) {
                    $pending = $pending->connectTimeout($owner['connect_timeout']);
                }
                $pending->get($urls[$index]);
            }
        });

        $documents = [];
        foreach ($requests as $index => $request) {
            $result = $results[(string) $index] ?? null;
            $documents[] = $result instanceof Response
                ? RemoteDocument::fromJson($request, $result->status(), $result->body())
                : new RemoteDocument($request, 0);
        }

        return $documents;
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
