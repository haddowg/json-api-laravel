<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Federation;

use haddowg\JsonApi\Remote\RemoteDocument;
use haddowg\JsonApi\Remote\RemoteRequest;
use haddowg\JsonApi\Remote\RemoteTransportInterface;

/**
 * A transport that can start a read before its answer is needed. In an include level the
 * remote provider starts each read as it queues it, polls the transport between the level's
 * steps, and finishes the reads when the level settles, so an owner works on a read while the
 * level's local relations load. A transport without it gets the level's reads in one
 * {@see send()} when the level settles.
 */
interface StartsRemoteReadsInterface extends RemoteTransportInterface
{
    /**
     * Starts `$request` and returns a handle for {@see finish()}, or `null` when this transport
     * sends it only through {@see send()}.
     */
    public function start(RemoteRequest $request): ?object;

    /**
     * Moves the started reads along without waiting for any of them.
     */
    public function poll(): void;

    /**
     * Waits for the reads `$started` names and answers them in the same order, as
     * {@see send()} would.
     *
     * @param list<object> $started handles {@see start()} returned
     *
     * @return list<RemoteDocument>
     */
    public function finish(array $started): array;
}
