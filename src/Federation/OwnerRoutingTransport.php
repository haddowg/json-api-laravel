<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Federation;

use haddowg\JsonApi\Remote\RemoteRequest;
use haddowg\JsonApi\Remote\RemoteTransportInterface;

/**
 * Hands each read to the transport its owner is configured with, an HTTP one or an
 * in-process one, and answers in the order the reads came in. The reads for one transport
 * go to it in one call, so the HTTP transport still sends them together. A read starts early
 * only when its owner's transport can start it ({@see StartsRemoteReadsInterface}).
 */
final class OwnerRoutingTransport implements StartsRemoteReadsInterface
{
    /**
     * The transport that started each read {@see start()} returned.
     *
     * @var \WeakMap<object, StartsRemoteReadsInterface>
     */
    private \WeakMap $startedBy;

    /**
     * @param array<string, RemoteTransportInterface> $transports owner name => the transport reaching it
     */
    public function __construct(private readonly array $transports)
    {
        $this->startedBy = new \WeakMap();
    }

    public function send(array $requests): array
    {
        $groups = [];
        foreach ($requests as $index => $request) {
            $transport = $this->transportFor($request);
            $key = \spl_object_id($transport);
            $groups[$key]['transport'] = $transport;
            $groups[$key]['requests'][$index] = $request;
        }

        $documents = [];
        foreach ($groups as $group) {
            $indices = \array_keys($group['requests']);
            foreach ($group['transport']->send(\array_values($group['requests'])) as $position => $document) {
                $documents[$indices[$position]] = $document;
            }
        }
        \ksort($documents);

        return \array_values($documents);
    }

    public function start(RemoteRequest $request): ?object
    {
        $transport = $this->transportFor($request);
        if (!$transport instanceof StartsRemoteReadsInterface) {
            return null;
        }

        $started = $transport->start($request);
        if ($started !== null) {
            $this->startedBy[$started] = $transport;
        }

        return $started;
    }

    public function poll(): void
    {
        $polled = [];
        foreach ($this->transports as $transport) {
            if ($transport instanceof StartsRemoteReadsInterface && !isset($polled[\spl_object_id($transport)])) {
                $polled[\spl_object_id($transport)] = true;
                $transport->poll();
            }
        }
    }

    public function finish(array $started): array
    {
        $groups = [];
        foreach ($started as $index => $read) {
            $transport = $this->startedBy[$read] ?? throw new \LogicException(\sprintf('%s::finish() takes the reads its start() returned.', self::class));
            $key = \spl_object_id($transport);
            $groups[$key]['transport'] = $transport;
            $groups[$key]['reads'][$index] = $read;
        }

        $documents = [];
        foreach ($groups as $group) {
            $indices = \array_keys($group['reads']);
            foreach ($group['transport']->finish(\array_values($group['reads'])) as $position => $document) {
                $documents[$indices[$position]] = $document;
            }
            foreach ($group['reads'] as $read) {
                unset($this->startedBy[$read]);
            }
        }
        \ksort($documents);

        return \array_values($documents);
    }

    private function transportFor(RemoteRequest $request): RemoteTransportInterface
    {
        return $this->transports[$request->owner] ?? throw new \LogicException(\sprintf(
            'No transport reaches the owner "%s". Configure it under jsonapi.federation.owners.',
            $request->owner,
        ));
    }
}
