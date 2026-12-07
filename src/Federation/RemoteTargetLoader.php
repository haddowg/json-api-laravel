<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Federation;

use haddowg\JsonApi\Remote\RemoteSerializer;
use haddowg\JsonApi\Remote\TargetLoaderInterface;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApiLaravel\Authorization\ViewableRows;
use haddowg\JsonApiLaravel\DataProvider\DataProviderRegistry;
use haddowg\JsonApiLaravel\DataProvider\FetchesManyInterface;

/**
 * Loads the targets of a remote resource's relations that its owner's answer didn't
 * include, through the provider of each target's type: a local type's own provider, which is
 * how an include path that leaves the owner and comes back loads, or the remote provider for
 * another remote type. One {@see FetchesManyInterface::fetchMany()} per call when the provider
 * has it, else one `fetchOne()` per id, and a local row only when its type's `view` gate
 * admits the caller.
 *
 * The include walk loads these targets ahead of rendering; this covers a target the walk
 * didn't reach.
 */
final class RemoteTargetLoader implements TargetLoaderInterface
{
    /**
     * @param \Closure(): DataProviderRegistry $providers
     * @param \Closure(): Server               $server    the server whose remote types this loader serves
     * @param \Closure(): ?ViewableRows        $rows
     */
    public function __construct(
        private readonly \Closure $providers,
        private readonly \Closure $server,
        private readonly \Closure $rows,
    ) {}

    public function loadTargets(string $type, array $ids, JsonApiRequestInterface $request): array
    {
        $server = ($this->server)();
        $providers = ($this->providers)();
        if ($ids === [] || !$server->hasSerializerFor($type) || !$providers->supportsType($type)) {
            return [];
        }

        $provider = $providers->forType($type);
        if ($provider instanceof FetchesManyInterface) {
            $rows = $provider->fetchMany($type, \array_values(\array_map(\strval(...), $ids)));
        } else {
            $rows = [];
            foreach ($ids as $id) {
                $row = $provider->fetchOne($type, (string) $id);
                if ($row !== null) {
                    $rows[] = $row;
                }
            }
        }

        $serializer = $server->serializerFor($type);
        $remote = $serializer instanceof RemoteSerializer;
        $gates = ($this->rows)();
        $found = [];
        foreach ($rows as $row) {
            if ($remote || $gates === null || $gates->allowsAs($row, $type)) {
                $found[$serializer->getId($row)] = $row;
            }
        }

        return $found;
    }
}
