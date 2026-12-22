<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\DataProvider;

use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApi\Collection\CursorCollectionResult;
use haddowg\JsonApi\Collection\LinkRows\InMemoryLinkRows;
use haddowg\JsonApi\Collection\LinkRows\LinkRowKeysInterface;
use haddowg\JsonApi\Collection\LinkRows\LinkRowQuery;
use haddowg\JsonApi\Collection\LinkRows\LinkRowQueryInterface;
use haddowg\JsonApi\Pagination\CursorWindow;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Schema\Relationship\IdentifiedMember;
use haddowg\JsonApi\Schema\Relationship\RelationshipLinkage;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApiLaravel\Authorization\GuardedTypes;

/**
 * Serves a `MorphToMany` declared with `identifiedBy()` from the `[type, id]` pairs its parents
 * store (ADR 0024). Core renders the linkage straight from the pairs, which is right for a member
 * type nothing scopes. Each scoped type, one with a global scope or a provider of its own that
 * hides rows, has its ids admitted in one key-only read per type across every parent before the
 * linkage renders, a page is cut or a count taken, so a hidden member is gone from all of them.
 * Members load as rows only when they render as resources: included, or on the related page.
 *
 * Each parent's members, admitted or loaded, are kept until {@see forget()}; the linkage seam hands
 * them to core as {@see IdentifiedMember} values.
 */
final class IdentifiedMorphMembers
{
    private ?Server $server = null;

    /**
     * @var \WeakMap<object, array<string, RelationshipLinkage>>
     */
    private \WeakMap $loaded;

    public function __construct(
        private readonly DataProviderRegistry $providers,
        private readonly GuardedTypes $guarded,
    ) {
        $this->loaded = new \WeakMap();
    }

    /**
     * Whether `$relation` reads its members' identifiers off the parent.
     *
     * @phpstan-assert-if-true MorphToMany $relation
     */
    public static function identifies(RelationInterface $relation): bool
    {
        return $relation instanceof MorphToMany && $relation->storesIdentifiers();
    }

    /**
     * Sets the server whose serializers render the members, and drops every loaded member.
     */
    public function bind(?Server $server): void
    {
        $this->server = $server;
        $this->forget();
    }

    /**
     * Drops every loaded member, so a pair a write just changed is read again.
     */
    public function forget(): void
    {
        $this->loaded = new \WeakMap();
    }

    /**
     * The declared types of `$relation` a scope may hide rows of.
     *
     * @return list<string>
     */
    public function guardedTypes(MorphToMany $relation): array
    {
        return \array_values(\array_filter(
            $relation->relatedTypes(),
            fn(string $type): bool => $this->guarded->isScoped($type),
        ));
    }

    /**
     * Supplies each of `$parents` its members, returning the loaded rows by type. With `$rows`
     * every member's row loads, one read per type, and a pair whose row doesn't come back is
     * dropped; otherwise only the scoped types are admitted, and nothing is supplied when no type
     * is scoped, so core renders the pairs as stored.
     *
     * @param list<object> $parents
     *
     * @return array<string, list<object>>
     */
    public function load(array $parents, MorphToMany $relation, JsonApiRequestInterface $request, bool $rows, ?string $parentType = null): array
    {
        // A queried relation's linkage is what its closure returns, which no scope narrows.
        if ($this->server === null || $parents === [] || $relation->isQueried() || (!$rows && $this->guardedTypes($relation) === [])) {
            return [];
        }

        $name = $relation->name();
        $loaded = [];
        $keys = $parentType !== null && $this->providers->supportsType($parentType) ? $this->providers->forType($parentType) : null;
        foreach ($this->members($this->server, $parents, $relation, $request, $rows, keys: $keys instanceof LinkRowKeysInterface ? $keys : null) as $index => $members) {
            $entry = $this->loaded[$parents[$index]] ?? [];
            $entry[$name] = new RelationshipLinkage($members);
            $this->loaded[$parents[$index]] = $entry;

            foreach ($members as $member) {
                if ($member->target !== null) {
                    $loaded[$member->type][\spl_object_id($member->target)] = $member->target;
                }
            }
        }

        return \array_map(\array_values(...), $loaded);
    }

    /**
     * Each of `$parents`' first page of members under `$criteria`'s window, in the related
     * endpoint's order, supplied as its linkage until {@see forget()}. An offset window is cut
     * from the members admitted for the whole level at once; a cursor window pages each parent
     * through {@see pageMembers()}, as the related endpoint does. With `$rows` the page's rows
     * load, one read per type across every page, and a member whose row doesn't come back is
     * left out. `$parentType` names the parents' type, whose provider may read link rows.
     *
     * @param list<object> $parents
     *
     * @return list<CollectionResult<IdentifiedMember>>
     */
    public function firstPages(Server $server, array $parents, MorphToMany $relation, CollectionCriteria $criteria, JsonApiRequestInterface $request, bool $rows, ?string $parentType = null): array
    {
        $provider = $parentType !== null && $this->providers->supportsType($parentType) ? $this->providers->forType($parentType) : null;

        if ($relation->isQueried()) {
            // A queried relation's closure returns each parent's page in the relation's own order.
            $query = LinkRowQuery::resolve($relation, request: $request, window: $criteria->window, countable: $criteria->wantsCount);
            $pages = $this->translatedPages($relation, \array_map(static fn(object $parent): CollectionResult => $relation->queryMembers($parent, $query, $request), $parents));
        } elseif ($criteria->window instanceof CursorWindow) {
            $pages = \array_map(
                fn(object $parent): CollectionResult => $this->pageMembers($server, $parent, $relation, $criteria, $request, $provider instanceof LinkRowQueryInterface ? $provider : null),
                $parents,
            );
        } else {
            $query = LinkRowQuery::resolve($relation, request: $request, window: $criteria->window, countable: $criteria->wantsCount);
            $pages = \array_map(
                static fn(array $members): CollectionResult => (new InMemoryLinkRows())->apply($members, $query),
                $this->members($server, $parents, $relation, $request, false, false, $provider instanceof LinkRowKeysInterface ? $provider : null),
            );
        }

        if ($rows) {
            $pages = $this->withTargets($server, $pages);
        }

        $name = $relation->name();
        foreach ($pages as $index => $page) {
            $entry = $this->loaded[$parents[$index]] ?? [];
            $entry[$name] = new RelationshipLinkage(self::identified($page));
            $this->loaded[$parents[$index]] = $entry;
        }

        return $pages;
    }

    /**
     * `$pages` with each member's row loaded, one read per type across every page. A member
     * whose row doesn't come back is left out; a type no provider serves keeps its pairs.
     *
     * @param list<CollectionResult<IdentifiedMember>> $pages
     *
     * @return list<CollectionResult<IdentifiedMember>>
     */
    private function withTargets(Server $server, array $pages): array
    {
        $ids = [];
        foreach ($pages as $page) {
            foreach (self::identified($page) as $member) {
                if ($server->hasSerializerFor($member->type) && $this->providers->supportsType($member->type)) {
                    $ids[$member->type][StoredIds::wireId($server, $member->type, $member->id)] = true;
                }
            }
        }

        $loaded = [];
        foreach ($ids as $type => $set) {
            $loaded[$type] = $this->fetch($server, $type, \array_map('strval', \array_keys($set)));
        }

        return \array_map(function (CollectionResult $page) use ($server, $loaded): CollectionResult {
            $kept = [];
            foreach (self::identified($page) as $member) {
                if (!isset($loaded[$member->type])) {
                    $kept[] = $member;

                    continue;
                }

                $row = $loaded[$member->type][StoredIds::wireId($server, $member->type, $member->id)] ?? null;
                if ($row !== null) {
                    $kept[] = $member->withTarget($row);
                }
            }

            return $page instanceof CursorCollectionResult
                ? new CursorCollectionResult($kept, $page->cursorBefore, $page->cursorAfter, $page->hasPrevious, $page->hasMore, $page->total)
                : new CollectionResult($kept, $page->total, $page->windowed, $page->hasMore);
        }, $pages);
    }

    /**
     * The {@see IdentifiedMember} values of `$page`, in order.
     *
     * @param CollectionResult<IdentifiedMember> $page
     *
     * @return list<IdentifiedMember>
     */
    private static function identified(CollectionResult $page): array
    {
        $members = [];
        foreach ($page->items as $member) {
            if ($member instanceof IdentifiedMember) {
                $members[] = $member;
            }
        }

        return $members;
    }

    /**
     * The members supplied for `$relation` on `$model`, admitting them first when a type is
     * scoped, or `null` when its pairs render as stored.
     */
    public function linkageFor(mixed $model, RelationInterface $relation, JsonApiRequestInterface $request): ?RelationshipLinkage
    {
        if (!\is_object($model) || !self::identifies($relation)) {
            return null;
        }

        $name = $relation->name();
        if (!isset($this->loaded[$model][$name])) {
            $this->load([$model], $relation, $request, false);
        }

        return $this->loaded[$model][$name] ?? null;
    }

    /**
     * How many admitted members each of `$parents` holds, in their order.
     *
     * @param list<object> $parents
     *
     * @return list<int>
     */
    public function counts(Server $server, array $parents, MorphToMany $relation, JsonApiRequestInterface $request): array
    {
        // A queried relation's closure counts its members.
        if ($relation->isQueried()) {
            return \array_map(static fn(object $parent): int => $relation->countMembers($parent, $request), $parents);
        }

        return \array_map(\count(...), $this->members($server, $parents, $relation, $request, false));
    }

    /**
     * The page of `$parent`'s admitted members per `$criteria`, as {@see IdentifiedMember} values
     * carrying their link rows but no member row. The request's `sort` and `filter` run over the
     * link rows' pivot fields, the relation's default order applying when it names no sort, and
     * the page is cut from the admitted set, so the total is exact and a count-free page knows
     * whether more follow. A relation declared with `identifiedByRows()` is read by the parent's
     * `$rows` query, in SQL on Eloquent, each scoped type narrowed first to the keys its
     * provider admits; an `identifiedBy()` closure's members are admitted and queried in memory.
     * A relation declared with `queriedBy()` hands the query to its closure, over every filter
     * and sort it declares, and nothing narrows it.
     *
     * @return CollectionResult<IdentifiedMember>
     */
    public function pageMembers(Server $server, object $parent, MorphToMany $relation, CollectionCriteria $criteria, JsonApiRequestInterface $request, ?LinkRowQueryInterface $rows = null): CollectionResult
    {
        $query = LinkRowQuery::resolve(
            $relation,
            $criteria->queryParameters->sort,
            $criteria->queryParameters->filter,
            $request,
            $criteria->window,
            $criteria->wantsCount,
        );

        if ($relation->isQueried()) {
            return $this->translatedPages($relation, [$relation->queryMembers($parent, $query, $request)])[0];
        }

        if ($query->fields !== null) {
            $rows ??= new InMemoryLinkRows();
            [$query] = $this->narrow($server, [$parent], $relation, $query, $rows, $request);

            // The link rows hold primary keys, which the page renders as the wire ids they
            // translate to.
            return $this->translatedPages($relation, [$rows->queryLinkRows($parent, $relation, $query, $request)])[0];
        }

        return (new InMemoryLinkRows())->apply($this->members($server, [$parent], $relation, $request, false, false)[0], $query);
    }

    /**
     * `$query` narrowed for each of `$parents` through core's one narrowing helper: one key read
     * of every parent's members of the scoped types through `$rows`, when it reads keys, else
     * in memory, then one admission per scoped type through its provider.
     *
     * @param list<object> $parents
     *
     * @return list<LinkRowQuery>
     */
    private function narrow(Server $server, array $parents, MorphToMany $relation, LinkRowQuery $query, ?LinkRowQueryInterface $rows, JsonApiRequestInterface $request): array
    {
        return $query->narrowed(
            $parents,
            $relation,
            $rows instanceof LinkRowKeysInterface ? $rows : new InMemoryLinkRows(),
            $this->guardedTypes($relation),
            fn(string $type, array $keys): array => $this->admittedKeys($server, $type, $keys, $relation),
            $request,
        );
    }

    /**
     * The storage keys among `$keys` that `$type`'s provider admits, each read as the wire id
     * it translates to when `$relation`'s pairs hold primary keys of a type with an alternate
     * key.
     *
     * @param list<string|int> $keys
     *
     * @return list<string|int>
     */
    private function admittedKeys(Server $server, string $type, array $keys, MorphToMany $relation): array
    {
        if (!$server->hasSerializerFor($type) || !$this->providers->supportsType($type)) {
            return [];
        }

        // Primary keys the pairs hold are admitted by the wire ids they translate to.
        $translated = StoredKeyTranslation::wireIds($this->providers, $relation, $type, $keys, $server);
        $byWireId = [];
        foreach ($keys as $key) {
            $wireId = $translated !== null ? $translated[StoredKeyTranslation::keyOf($key)] ?? null : StoredIds::wireId($server, $type, $key);
            if ($wireId !== null) {
                $byWireId[$wireId][] = $key;
            }
        }

        $admitted = [];
        foreach ($this->admit($server, $type, \array_map('strval', \array_keys($byWireId))) as $id) {
            \array_push($admitted, ...$byWireId[$id] ?? []);
        }

        return $admitted;
    }

    /**
     * The members of a relation declared with `identifiedByRows()` that `$parent` links but a
     * scope hides, as storage `[type, id]` pairs, for a write to keep.
     *
     * @return list<array{0: string, 1: string|int}>
     */
    public function hiddenMembers(Server $server, object $parent, MorphToMany $relation, ?LinkRowQueryInterface $rows, JsonApiRequestInterface $request): array
    {
        if ($this->guardedTypes($relation) === []) {
            return [];
        }

        [$query] = $this->narrow($server, [$parent], $relation, LinkRowQuery::resolve($relation, request: $request), $rows, $request);
        $hidden = [];
        foreach ($relation->identifiedMembers($parent, $request) as $member) {
            if (!$query->admits($member)) {
                $hidden[] = [$member->type, $member->id];
            }
        }

        return $hidden;
    }

    /**
     * The related page: the {@see pageMembers()} page with only its rows loaded, one read per
     * type. `$types` receives the type each row renders as, keyed by object id, since one class
     * may serve several, and `$pivots` the `meta.pivot` each row renders, keyed the same way.
     *
     * @param array<int, string>               $types
     * @param array<int, array<string, mixed>> $pivots
     *
     * @return CollectionResult<object>
     */
    public function page(Server $server, object $parent, MorphToMany $relation, CollectionCriteria $criteria, JsonApiRequestInterface $request, array &$types, ?LinkRowQueryInterface $rows = null, array &$pivots = []): CollectionResult
    {
        $page = $this->pageMembers($server, $parent, $relation, $criteria, $request, $rows);
        $members = [];
        foreach ($page->items as $member) {
            if ($member instanceof IdentifiedMember) {
                $members[] = $member;
            }
        }

        $loaded = $this->rows($server, $members, $types, $relation->pivotFields() !== [] ? $relation : null, $parent, $request, $pivots);

        return new CollectionResult($loaded, $page->total, $page->windowed, $page->hasMore);
    }

    /**
     * `$parent`'s members of `$relation` with their link rows, keyed by type and wire id.
     *
     * @return array<string, IdentifiedMember>
     */
    public function membersByKey(Server $server, object $parent, MorphToMany $relation, JsonApiRequestInterface $request): array
    {
        $keyed = [];
        foreach (StoredKeyTranslation::members($this->providers, $relation, \array_values($relation->identifiedMembers($parent, $request)), $server) as $member) {
            $keyed[$member->type . "\0" . StoredIds::wireId($server, $member->type, $member->id)] = $member;
        }

        return $keyed;
    }

    /**
     * Every stored pair of `$relation` on `$parent`, as wire `[type, id]` pairs.
     *
     * @return list<array{0: string, 1: string}>
     */
    public function wirePairs(Server $server, object $parent, MorphToMany $relation, JsonApiRequestInterface $request): array
    {
        return StoredKeyTranslation::wirePairs($this->providers, $server, $relation, $relation->storedIdentifierList($parent, $request));
    }

    /**
     * The stored pairs of `$relation` on `$parent` whose type is scoped and whose row the scope
     * hides, as wire `[type, id]` pairs: a replace leaves them attached.
     *
     * @return list<array{0: string, 1: string}>
     */
    public function hiddenPairs(Server $server, object $parent, MorphToMany $relation, JsonApiRequestInterface $request): array
    {
        $guarded = $this->guardedTypes($relation);
        $admitted = \array_map(
            fn(IdentifiedMember $member): string => $member->type . "\0" . StoredIds::wireId($server, $member->type, $member->id),
            $this->members($server, [$parent], $relation, $request, false)[0],
        );

        $hidden = [];
        foreach (StoredKeyTranslation::wirePairs($this->providers, $server, $relation, $relation->storedIdentifierList($parent, $request)) as [$type, $id]) {
            if (\in_array($type, $guarded, true) && !\in_array($type . "\0" . $id, $admitted, true)) {
                $hidden[] = [$type, $id];
            }
        }

        return $hidden;
    }

    /**
     * Each parent's members, each with its link row, in the relation's default order unless
     * `$ordered` is off, else in pair order: with `$rows` loaded, otherwise with each scoped type
     * admitted and the rest kept unloaded. A type no provider serves keeps its pairs unloaded.
     *
     * @param list<object> $parents
     *
     * @return list<list<IdentifiedMember>>
     */
    private function members(Server $server, array $parents, MorphToMany $relation, JsonApiRequestInterface $request, bool $rows, bool $ordered = true, ?LinkRowKeysInterface $keys = null): array
    {
        $guarded = $this->guardedTypes($relation);

        // A declared relation's scoped types are narrowed through core's helper, one key read
        // and one admission per type for the whole batch.
        if (!$rows && $relation->linkRowFields() !== null && $guarded !== []) {
            $members = [];
            $queries = LinkRowQuery::resolve($relation, request: $request)->narrowed(
                $parents,
                $relation,
                $keys ?? new InMemoryLinkRows(),
                $guarded,
                fn(string $type, array $stored): array => $this->admittedKeys($server, $type, $stored, $relation),
                $request,
            );
            foreach ($parents as $index => $parent) {
                $query = $ordered ? $queries[$index] : new LinkRowQuery(fields: $queries[$index]->fields, admitted: $queries[$index]->admitted);
                $items = (new InMemoryLinkRows())->apply($relation->identifiedMembers($parent, $request), $query)->items;
                $members[] = \is_array($items) ? \array_values($items) : \iterator_to_array($items, false);
            }

            return $this->translatedLists($relation, $members);
        }

        // Pairs holding primary keys read as the wire ids they translate to from here on.
        $lists = $this->translatedLists($relation, \array_map(static fn(object $parent): array => \array_values($relation->identifiedMembers($parent, $request)), $parents));
        $keysByType = [];
        foreach ($lists as $list) {
            foreach ($list as $member) {
                $keysByType[$member->type][] = $member->id;
            }
        }

        $loaded = [];
        $admitted = [];
        foreach ($keysByType as $type => $keys) {
            if (!$server->hasSerializerFor($type) || !$this->providers->supportsType($type)) {
                continue;
            }

            $ids = \array_values(\array_unique(\array_map(fn(string|int $key): string => StoredIds::wireId($server, $type, $key), $keys)));
            if ($rows) {
                $loaded[$type] = $this->fetch($server, $type, $ids);
            } elseif (\in_array($type, $guarded, true)) {
                $admitted[$type] = \array_flip($this->admit($server, $type, $ids));
            }
        }

        $order = $ordered ? LinkRowQuery::resolve($relation, request: $request) : null;
        $members = [];
        foreach ($parents as $index => $parent) {
            $kept = [];
            foreach ($lists[$index] as $member) {
                if (!isset($loaded[$member->type]) && !isset($admitted[$member->type])) {
                    $kept[] = $member;

                    continue;
                }

                $id = StoredIds::wireId($server, $member->type, $member->id);
                if (isset($loaded[$member->type][$id])) {
                    $kept[] = $member->withTarget($loaded[$member->type][$id]);
                } elseif (isset($admitted[$member->type][$id])) {
                    $kept[] = $member;
                }
            }

            if ($order !== null && $order->sorts !== []) {
                $items = (new InMemoryLinkRows())->apply($kept, $order)->items;
                $kept = \is_array($items) ? \array_values($items) : \iterator_to_array($items, false);
            }
            $members[] = $kept;
        }

        return $members;
    }

    /**
     * The rows of `$members`, in their order, one read per type, leaving out a member whose row
     * doesn't come back.
     *
     * @param list<IdentifiedMember>           $members
     * @param array<int, string>               $types   receives each row's type, keyed by object id
     * @param array<int, array<string, mixed>> $pivots  receives each row's `meta.pivot` when `$pivoted` declares pivot fields
     *
     * @return list<object>
     */
    private function rows(Server $server, array $members, array &$types, ?MorphToMany $pivoted = null, ?object $parent = null, ?JsonApiRequestInterface $request = null, array &$pivots = []): array
    {
        $ids = [];
        foreach ($members as $member) {
            if ($server->hasSerializerFor($member->type) && $this->providers->supportsType($member->type)) {
                $ids[$member->type][StoredIds::wireId($server, $member->type, $member->id)] = true;
            }
        }

        $loaded = [];
        foreach ($ids as $type => $set) {
            $loaded[$type] = $this->fetch($server, $type, \array_map('strval', \array_keys($set)));
        }

        $rows = [];
        foreach ($members as $member) {
            $row = $loaded[$member->type][StoredIds::wireId($server, $member->type, $member->id)] ?? null;
            if ($row !== null) {
                $rows[] = $row;
                $types[\spl_object_id($row)] = $member->type;
                if ($pivoted !== null && $request !== null) {
                    $pivots[\spl_object_id($row)] = $pivoted->pivotValues($member->withTarget($row), $parent, $request, $server->outputTimezone());
                }
            }
        }

        return $rows;
    }

    /**
     * The rows of `$type` among `$ids` its provider serves, keyed by wire id.
     *
     * @param list<string> $ids
     *
     * @return array<string, object>
     */
    private function fetch(Server $server, string $type, array $ids): array
    {
        $provider = $this->providers->forType($type);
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

    /**
     * The ids among `$ids` the provider of `$type` serves: one key-only read when it can, else one
     * load by id, else one `fetchOne()` per id.
     *
     * @param list<string> $ids
     *
     * @return list<string>
     */
    private function admit(Server $server, string $type, array $ids): array
    {
        $provider = $this->providers->forType($type);
        if ($provider instanceof AdmitsIdsInterface) {
            return $provider->admitIds($type, $ids);
        }

        return \array_map('strval', \array_keys($this->fetch($server, $type, $ids)));
    }

    /**
     * Each of `$lists`' members with its stored key translated to its wire id where its
     * type's pairs hold primary keys, one lookup per type across every list.
     *
     * @param list<list<IdentifiedMember>> $lists
     *
     * @return list<list<IdentifiedMember>>
     */
    private function translatedLists(MorphToMany $relation, array $lists): array
    {
        return StoredKeyTranslation::memberLists($this->providers, $relation, $lists, $this->server);
    }

    /**
     * {@see translatedLists()} over pages of members.
     *
     * @param list<CollectionResult<IdentifiedMember>> $pages
     *
     * @return list<CollectionResult<IdentifiedMember>>
     */
    private function translatedPages(MorphToMany $relation, array $pages): array
    {
        if (!StoredKeyTranslation::translatesAny($this->providers, $relation)) {
            return $pages;
        }

        $lists = $this->translatedLists($relation, \array_map(self::identified(...), $pages));

        return \array_map(static fn(CollectionResult $page, array $members): CollectionResult => match (true) {
            $page instanceof CursorCollectionResult => new CursorCollectionResult($members, $page->cursorBefore, $page->cursorAfter, $page->hasPrevious, $page->hasMore, $page->total),
            default => new CollectionResult($members, $page->total, $page->windowed, $page->hasMore),
        }, $pages, $lists);
    }

    /**
     * The storage key a wire id names for `$type`, through the id encoder its resource declares.
     */
    public function storageKey(Server $server, string $type, string $id): string|int
    {
        $serializer = $server->hasSerializerFor($type) ? $server->serializerFor($type) : null;
        if ($serializer instanceof AbstractResource) {
            foreach ($serializer->allFields() as $field) {
                if ($field instanceof Id) {
                    $key = $field->encoder()?->decode($id) ?? $id;

                    return \is_int($key) || \is_string($key) ? $key : $id;
                }
            }
        }

        return $id;
    }

}
