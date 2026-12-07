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
     * @param array<string, RemoteTransportInterface> $transports owner name => the transport reaching it
     */
    public function __construct(private readonly array $transports) {}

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

    public function start(array $requests): void
    {
        $groups = [];
        foreach ($requests as $request) {
            $transport = $this->transportFor($request);
            if ($transport instanceof StartsRemoteReadsInterface) {
                $groups[\spl_object_id($transport)]['transport'] = $transport;
                $groups[\spl_object_id($transport)]['requests'][] = $request;
            }
        }
        foreach ($groups as $group) {
            $group['transport']->start($group['requests']);
        }
    }

    public function progress(): void
    {
        foreach ($this->distinct() as $transport) {
            if ($transport instanceof StartsRemoteReadsInterface) {
                $transport->progress();
            }
        }
    }

    /**
     * Cancels the started reads of every HTTP transport that no {@see send()} took.
     */
    public function reset(): void
    {
        foreach ($this->distinct() as $transport) {
            if ($transport instanceof HttpRemoteTransport) {
                $transport->reset();
            }
        }
    }

    /**
     * @return array<int, RemoteTransportInterface>
     */
    private function distinct(): array
    {
        $distinct = [];
        foreach ($this->transports as $transport) {
            $distinct[\spl_object_id($transport)] = $transport;
        }

        return $distinct;
    }

    private function transportFor(RemoteRequest $request): RemoteTransportInterface
    {
        return $this->transports[$request->owner] ?? throw new \LogicException(\sprintf(
            'No transport reaches the owner "%s". Configure it under jsonapi.federation.owners.',
            $request->owner,
        ));
    }
}
