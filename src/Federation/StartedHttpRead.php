<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Federation;

use GuzzleHttp\Promise\PromiseInterface;
use haddowg\JsonApi\Remote\RemoteRequest;

/**
 * A read {@see HttpRemoteTransport::start()} sent, with the promise of its answer.
 *
 * @internal
 */
final class StartedHttpRead
{
    public function __construct(
        public readonly RemoteRequest $request,
        public PromiseInterface $promise,
    ) {}
}
