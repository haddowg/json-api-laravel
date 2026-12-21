<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\DataProvider;

use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\MorphTo;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Schema\Relationship\IdentifiedMember;
use haddowg\JsonApi\Schema\Relationship\ToOneRelationshipLinkage;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApiLaravel\Authorization\GuardedTypes;
use haddowg\JsonApiLaravel\Authorization\ViewableRows;
use haddowg\JsonApiLaravel\Server\ServerRegistry;

/**
 * Loads the targets of a `MorphTo` declared with `identifiedBy()` from the `[type, id]` pairs
 * its parents store. Core renders such a relation's linkage straight from the pair,
 * which is right for a target type nothing guards. A guarded type's targets are loaded whenever
 * the linkage renders, so a hidden one renders as none, and every type's targets are loaded when
 * they render as resources: included, or on the related endpoint.
 *
 * Each type's ids load in one read through that type's own provider, the read
 * `GET /{type}/{id}` makes, so a global scope or a scoping provider hides a target exactly as it
 * hides the row there. Each parent then holds its target, or none when the provider didn't return
 * it, until {@see forget()}; the linkage seam hands that answer to core.
 */
final class IdentifiedMorphTargets
{
    private ?Server $server = null;

    private string $serverName = ServerRegistry::DEFAULT_SERVER;

    /**
     * @var \WeakMap<object, array<string, ToOneRelationshipLinkage>>
     */
    private \WeakMap $loaded;

    public function __construct(
        private readonly DataProviderRegistry $providers,
        private readonly GuardedTypes $guarded,
        private readonly ViewableRows $rows,
    ) {
        $this->loaded = new \WeakMap();
    }

    /**
     * Whether `$relation` reads its target's identifier off the parent.
     *
     * @phpstan-assert-if-true MorphTo $relation
     */
    public static function identifies(RelationInterface $relation): bool
    {
        return $relation instanceof MorphTo && $relation->storesIdentifiers();
    }

    /**
     * Sets the server, named `$serverName`, whose serializers render the loaded targets, and drops
     * every loaded target. A null name is the `default` server.
     */
    public function bind(?Server $server, ?string $serverName = null): void
    {
        $this->server = $server;
        $this->serverName = $serverName ?? ServerRegistry::DEFAULT_SERVER;
        $this->forget();
    }

    /**
     * Drops every loaded target, so a pair a write just changed is read again.
     */
    public function forget(): void
    {
        $this->loaded = new \WeakMap();
    }

    /**
     * The declared types of `$relation` whose rows are guarded on the bound server. A relation
     * that declares its own read check on `$parent` guards every type a provider serves, so a
     * missing target reads as none rather than its pair.
     *
     * @return list<string>
     */
    public function guardedTypes(MorphTo $relation, ?object $parent = null): array
    {
        if ($parent !== null && $this->rows->declaresReadCheck($parent, $relation)) {
            // A type no provider serves has nothing to load, so its pair still renders.
            return \array_values(\array_filter($relation->relatedTypes(), $this->providers->supportsType(...)));
        }

        return \array_values(\array_filter(
            $relation->relatedTypes(),
            fn(string $type): bool => $this->guarded->isGuarded($this->serverName, $type),
        ));
    }

    /**
     * Whether a target of `$type` must be loaded to be checked before `$relation`'s linkage
     * renders it on `$parent`, whatever its provider's scope: the relation declares its own
     * read check, or the type a `view` check that can refuse a row.
     */
    public function gatesRows(RelationInterface $relation, string $type, object $parent): bool
    {
        return $this->rows->declaresReadCheck($parent, $relation) || $this->guarded->gatesRows($this->serverName, $type);
    }

    /**
     * Loads the targets `$relation` identifies on each of `$parents` not loaded yet, one read per
     * type, and returns the targets loaded by type. With `$types`, only pairs of those types load;
     * the others stay unloaded and render as their pair.
     *
     * @param iterable<object>  $parents
     * @param list<string>|null $types
     *
     * @return array<string, list<object>>
     */
    public function load(iterable $parents, MorphTo $relation, JsonApiRequestInterface $request, ?array $types = null): array
    {
        if ($this->server === null) {
            return [];
        }

        $name = $relation->name();
        $pending = [];
        foreach ($parents as $parent) {
            if (!isset($this->loaded[$parent][$name])) {
                $pending[] = $parent;
            }
        }

        // A pair holding the primary key of a type whose Id reads an alternate key renders
        // the wire id it translates to, loaded or not.
        $translated = [];
        $rows = [];
        $targets = [];
        foreach ($relation->storedIdentifiers($pending, $request) as $type => $keys) {
            $wireIds = StoredKeyTranslation::wireIds($this->providers, $relation, $type, $keys, $this->server);
            if ($wireIds !== null) {
                $translated[$type] = $wireIds;
            }
            if ($types === null || \in_array($type, $types, true) || ($wireIds !== null && $this->rendersMeta($type))) {
                $rows[$type] = $this->fetch($this->server, $type, $wireIds !== null ? \array_values($wireIds) : $keys, $wireIds !== null);
                $targets[$type] = \array_values($rows[$type]);
            }
        }
        if ($rows === [] && $translated === []) {
            return [];
        }

        foreach ($pending as $parent) {
            $pair = $relation->storedIdentifier($parent, $request);
            if ($pair !== null && !isset($rows[$pair[0]]) && !isset($translated[$pair[0]])) {
                continue;
            }

            $entry = $this->loaded[$parent] ?? [];
            $entry[$name] = $this->linkageOf($pair, $rows, $translated);
            $this->loaded[$parent] = $entry;
        }

        return \array_filter($targets, static fn(array $loaded): bool => $loaded !== []);
    }

    /**
     * The linkage `$pair` renders: its loaded target, none when its type loaded and the row
     * isn't there, and for a pair holding a primary key the wire id it translates to, or
     * none when no row holds the key.
     *
     * @param array{0: string, 1: string|int}|null      $pair
     * @param array<string, array<string, object>>      $rows       the loaded rows by type and wire id
     * @param array<string, array<string, string>>      $translated the translated wire ids by type and stored key
     */
    private function linkageOf(?array $pair, array $rows, array $translated): ToOneRelationshipLinkage
    {
        \assert($this->server !== null);
        if ($pair === null) {
            return ToOneRelationshipLinkage::none();
        }

        [$type, $key] = $pair;
        $wireId = isset($translated[$type]) ? $translated[$type][StoredKeyTranslation::keyOf($key)] ?? null : StoredIds::wireId($this->server, $type, $key);
        if ($wireId === null) {
            return ToOneRelationshipLinkage::none();
        }
        if (!isset($rows[$type])) {
            return ToOneRelationshipLinkage::identified(new IdentifiedMember($type, $wireId));
        }

        $target = $rows[$type][StoredIds::canonical($wireId)] ?? null;

        return match (true) {
            $target === null => ToOneRelationshipLinkage::none(),
            isset($translated[$type]) => ToOneRelationshipLinkage::identified(new IdentifiedMember($type, $wireId, $target)),
            default => ToOneRelationshipLinkage::to($target),
        };
    }

    /**
     * Whether `$type`'s serializer renders meta of its own, which a translated pair can't
     * carry without its row, so the row loads.
     */
    private function rendersMeta(string $type): bool
    {
        if ($this->server === null || !$this->server->hasSerializerFor($type)) {
            return false;
        }

        $serializer = $this->server->serializerFor($type);

        return !$serializer instanceof AbstractResource
            || (new \ReflectionMethod($serializer, 'getMeta'))->getDeclaringClass()->getName() !== AbstractResource::class;
    }

    /**
     * The target loaded for `$relation` on `$model`, loading it first when its pair names a
     * guarded type, or `null` when its pair renders as stored.
     */
    public function linkageFor(mixed $model, RelationInterface $relation, JsonApiRequestInterface $request): ?ToOneRelationshipLinkage
    {
        if (!\is_object($model) || !self::identifies($relation)) {
            return null;
        }

        $name = $relation->name();
        if (!isset($this->loaded[$model][$name])) {
            $this->load([$model], $relation, $request, $this->guardedTypes($relation, $model));
        }

        return $this->loaded[$model][$name] ?? null;
    }

    /**
     * The rows of `$type` among the stored `$keys` its provider serves, keyed by wire id.
     *
     * @param list<string|int> $keys the stored keys, or wire ids with `$wire`
     *
     * @return array<string, object>
     */
    private function fetch(Server $server, string $type, array $keys, bool $wire = false): array
    {
        if ($keys === [] || !$this->providers->supportsType($type) || !$server->hasSerializerFor($type)) {
            return [];
        }

        $provider = $this->providers->forType($type);
        $ids = $wire ? \array_map('strval', $keys) : \array_map(fn(string|int $key): string => StoredIds::wireId($server, $type, $key), $keys);

        if ($provider instanceof FetchesManyInterface) {
            $found = $provider->fetchMany($type, $ids);
        } else {
            $found = [];
            foreach ($ids as $id) {
                $row = $provider->fetchOne($type, $id);
                if ($row !== null) {
                    $found[] = $row;
                }
            }
        }

        $serializer = $server->serializerFor($type);
        $byId = [];
        foreach ($found as $row) {
            // Keyed as a stored id reads, a uuid-like one in lower case.
            $byId[StoredIds::canonical($serializer->getId($row))] = $row;
        }

        return $byId;
    }

}
