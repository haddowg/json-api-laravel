<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\DataProvider;

use haddowg\JsonApi\Resource\Field\MorphTo;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Field\StoredIdForms;
use haddowg\JsonApi\Schema\Relationship\IdentifiedMember;
use haddowg\JsonApi\Server\Server;

/**
 * Translates the ids a polymorphic relation's stored pairs hold for a type whose `Id` reads
 * an alternate key: the primary key a pair holds to the wire id it renders, and a wire id
 * back to the primary key a filter compares or a write stores, through the type's provider
 * ({@see TranslatesStoredKeysInterface}). A relation declaring `storesAlternateKeys()`, and
 * a type whose provider keeps rows by wire id, need no translation.
 *
 * @internal
 */
final class StoredKeyTranslation
{
    /**
     * The provider translating `$relation`'s stored pairs of `$type`, or `null` when they hold
     * the wire id already.
     */
    public static function translatorOf(DataProviderRegistry $providers, RelationInterface $relation, string $type): ?TranslatesStoredKeysInterface
    {
        if (($relation instanceof MorphTo || $relation instanceof MorphToMany) && $relation->storesAlternateKeys()) {
            return null;
        }
        return $providers->storedKeyTranslatorFor($type);
    }

    /**
     * Whether any type `$relation` declares has stored pairs to translate.
     */
    public static function translatesAny(DataProviderRegistry $providers, RelationInterface $relation): bool
    {
        foreach ($relation->relatedTypes() as $type) {
            if (self::translatorOf($providers, $relation, $type) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * The wire ids of `$relation`'s stored keys `$keys` of `$type`, keyed by each key as
     * {@see self::keyOf()} gives it, when its pairs hold the primary key of a type whose `Id`
     * reads an alternate key; `null` when they hold the wire id already. A key no row holds,
     * whatever the caller may see, is a {@see DanglingStoredPair}, unless `$dangling` lets
     * it be left out, as a filter comparing stored keys does. `$server` names the relation's
     * type in that error.
     *
     * @throws DanglingStoredPair
     *
     * @param iterable<string|int|\Stringable> $keys
     *
     * @return array<string, string>|null
     */
    public static function wireIds(DataProviderRegistry $providers, RelationInterface $relation, string $type, iterable $keys, ?Server $server = null, bool $dangling = false): ?array
    {
        $translator = self::translatorOf($providers, $relation, $type);
        if ($translator === null) {
            return null;
        }

        $unique = [];
        foreach ($keys as $key) {
            $unique[self::keyOf($key)] = $key instanceof \Stringable ? (string) $key : $key;
        }
        if ($unique === []) {
            return [];
        }

        $wireIds = [];
        foreach ($translator->wireIdsOfStoredKeys($type, \array_values($unique)) as $key => $wireId) {
            $wireIds[self::keyOf($key)] = $wireId;
        }
        // The lookup ignores scope, so a key it misses names no row at all.
        if (!$dangling) {
            foreach ($unique as $mapKey => $key) {
                if (!isset($wireIds[(string) $mapKey])) {
                    throw DanglingStoredPair::for(self::parentTypeOf($server, $relation), $relation->name(), $type, $key);
                }
            }
        }

        return $wireIds;
    }

    /**
     * The stored keys of `$type`'s rows with the wire ids `$wireIds`, keyed by wire id as
     * sent, when `$relation`'s pairs hold the primary key of a type whose `Id` reads an
     * alternate key; `null` when they hold the wire id. A wire id no row holds is left out.
     *
     * @param list<string> $wireIds
     *
     * @return array<string, string|int>|null
     */
    public static function storedKeys(DataProviderRegistry $providers, RelationInterface $relation, string $type, array $wireIds): ?array
    {
        $translator = self::translatorOf($providers, $relation, $type);
        if ($translator === null) {
            return null;
        }

        return $wireIds === [] ? [] : $translator->storedKeysOfWireIds($type, \array_values(\array_unique($wireIds)));
    }

    /**
     * `$relation`'s stored `[type, key]` pairs as `[type, wire id]`: a key a pair holding a
     * primary key translates through the type's provider, one lookup per type, and any other
     * through the type's id encoder. A pair whose primary key no row holds is a
     * {@see DanglingStoredPair}.
     *
     * @param iterable<array{0: string, 1: string|int}> $pairs
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function wirePairs(DataProviderRegistry $providers, Server $server, RelationInterface $relation, iterable $pairs): array
    {
        $pairs = \is_array($pairs) ? \array_values($pairs) : \iterator_to_array($pairs, false);
        $keys = [];
        foreach ($pairs as [$type, $key]) {
            $keys[$type][] = $key;
        }
        $maps = [];
        foreach ($keys as $type => $typeKeys) {
            $maps[$type] = self::wireIds($providers, $relation, $type, $typeKeys, $server);
        }

        $wire = [];
        foreach ($pairs as [$type, $key]) {
            $map = $maps[$type] ?? null;
            if ($map === null) {
                $wire[] = [$type, StoredIds::wireId($server, $type, $key)];
            } elseif (isset($map[self::keyOf($key)])) {
                $wire[] = [$type, $map[self::keyOf($key)]];
            }
        }

        return $wire;
    }

    /**
     * Each of `$members` with its stored key translated to its wire id where its type's pairs
     * hold primary keys, one lookup per type. A member whose primary key no row holds is a
     * {@see DanglingStoredPair}.
     *
     * @param list<IdentifiedMember> $members
     *
     * @return list<IdentifiedMember>
     */
    public static function members(DataProviderRegistry $providers, RelationInterface $relation, array $members, ?Server $server = null): array
    {
        return self::memberLists($providers, $relation, [$members], $server)[0];
    }

    /**
     * {@see members()} over several lists, one lookup per type across them all.
     *
     * @param list<list<IdentifiedMember>> $lists
     *
     * @return list<list<IdentifiedMember>>
     */
    public static function memberLists(DataProviderRegistry $providers, RelationInterface $relation, array $lists, ?Server $server = null): array
    {
        $keys = [];
        foreach ($lists as $members) {
            foreach ($members as $member) {
                $keys[$member->type][] = $member->id;
            }
        }
        $maps = [];
        foreach ($keys as $type => $typeKeys) {
            $map = self::wireIds($providers, $relation, $type, $typeKeys, $server);
            if ($map !== null) {
                $maps[$type] = $map;
            }
        }
        if ($maps === []) {
            return $lists;
        }

        return \array_map(static function (array $members) use ($maps): array {
            $translated = [];
            foreach ($members as $member) {
                if (!isset($maps[$member->type])) {
                    $translated[] = $member;

                    continue;
                }
                $wireId = $maps[$member->type][self::keyOf($member->id)] ?? null;
                if ($wireId !== null) {
                    $translated[] = new IdentifiedMember($member->type, $wireId, $member->target, $member->row);
                }
            }

            return $translated;
        }, $lists);
    }

    /**
     * The type whose resource declares `$relation` on `$server`, found by identity, or `null`.
     */
    private static function parentTypeOf(?Server $server, RelationInterface $relation): ?string
    {
        foreach ($server?->resources()->types() ?? [] as $type) {
            if ($server->hasResourceFor($type) && \in_array($relation, $server->resourceFor($type)->allFields(), true)) {
                return $type;
            }
        }

        return null;
    }

    /**
     * A stored key as a map key: its string, a uuid-shaped one in lower case.
     */
    public static function keyOf(string|int|\Stringable $key): string
    {
        return StoredIdForms::comparable($key instanceof \Stringable ? (string) $key : $key);
    }
}
