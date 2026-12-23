<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\DataProvider;

use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApi\Operation\QueryParameters;
use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Pagination\PaginatorInterface;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Request\RelatedQuery;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\HookedRelationInterface;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\PivotRelationInterface;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Filter\FilterDefaults;
use haddowg\JsonApi\Schema\Profile\RelationshipQueriesProfile;
use haddowg\JsonApi\Schema\Relationship\IdentifiedMember;
use haddowg\JsonApi\Schema\Relationship\RelationshipLinkage;
use haddowg\JsonApi\Schema\Relationship\RelationshipPagination;
use haddowg\JsonApi\Schema\Relationship\ToOneRelationshipLinkage;
use haddowg\JsonApi\Serializer\IncludeControlsInterface;
use haddowg\JsonApi\Serializer\RelationshipLinkageInterface;
use haddowg\JsonApi\Serializer\SerializerInterface;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\EagerMatch;
use haddowg\JsonApiLaravel\Serializer\WindowedRelationshipLinkage;
use haddowg\JsonApiLaravel\Serializer\WindowedRelationshipPagination;
use haddowg\JsonApiLaravel\Server\TypeMetadataResolver;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation as EloquentRelation;

/**
 * Laravel-style batch eager-loading of a read's effective `?include` tree, so an included
 * relationship does not N+1: one batched call loads a relation for every
 * source entity at a level, then its loaded targets seed the next level. Provider-agnostic
 * — the per-relation load runs through the SPI's
 * {@see DataProviderInterface::fetchRelatedCollectionBatch()}, so it
 * batches includes for EVERY batching provider (the in-memory witness AND the Eloquent
 * reference) per level, with no per-provider branching.
 *
 * Each level loads in PLAIN-INCLUDE (fast-path) mode: an empty filter/sort criteria with a
 * NULL window, so the batch loads the WHOLE related set per parent — byte-for-byte the rows
 * a lazy read would have materialised. How a parent takes its batched value depends on the
 * parent:
 *  - an **Eloquent model** takes `$model->setRelation($column, $value)` — which makes
 *    `relationLoaded()` true, so the load-state seam then reports loaded and core reads the
 *    linkage off the model without a query. A to-many read for its order or a filter default
 *    also gets the value as out-of-band linkage, since the server's load state never reports
 *    such a relation loaded ({@see \haddowg\JsonApiLaravel\Serializer\ProviderReadLoadState});
 *  - any **other object** (an in-memory POPO) is left untouched and gets the value as
 *    out-of-band linkage for this request. An in-memory record is shared by every request, so
 *    a write onto it would outlive the read.
 *
 * Batching is a pure optimization: a relation/provider that cannot batch falls back to a
 * lazy load and the rendered document is identical. The orchestrator skips such a relation
 * (the serializer reads it off the parent on demand):
 *  - a **polymorphic** relation (more than one related type) is skipped here, so even the
 *    in-memory provider (which CAN read a mixed set) is left lazy, keeping includes
 *    byte-identical across providers;
 *  - a related type with no batching provider is skipped;
 *  - a parent the provider's {@see RelatedBatch} holds no entry for was not loaded, so it
 *    renders its own relation. A provider that cannot batch a relation returns an empty
 *    batch, and every parent renders lazily.
 *
 * A relation whose related type is served by its own provider (not the parent's, not a
 * reference provider) is different: that provider may scope its rows, and the related endpoint
 * reads the members through it. Such a relation is never batched through the parent's provider.
 * Whenever it renders (included, or as linkage without an include), batching on or off, the
 * related provider's {@see DataProviderInterface::fetchRelatedCollectionBatch()} loads it for
 * the whole level in one call, and a parent that batch leaves out is read on its own:
 *  - a monomorphic to-many's members come from the batch, or from that parent's
 *    {@see DataProviderInterface::fetchRelatedCollection()}, and are handed back as out-of-band
 *    linkage rather than written onto the parent;
 *  - a monomorphic to-one's target comes from the batch through {@see ScopedToOneTargets}, so
 *    the parent needs no relation method. A parent the batch leaves out loads as any other
 *    to-one and is checked against the provider when it renders.
 * A polymorphic relation reaching such a type has its members narrowed per member type instead.
 *
 * A to-many with a paginator ({@see Server::linkagePaginator()}) loads only its first page
 * wherever its linkage renders, at every level and batching on or off, read the way its related
 * endpoint reads it ({@see RelationshipWindowBatcher::firstPages()}), and the walk descends into
 * that page alone. A primary-level page the Relationship Queries window already supplies is used
 * as it is. The pages' pagination is read back through {@see pagination()}.
 *
 * Beyond the `?include` tree it also preloads the one relation class that renders linkage
 * on EVERY read regardless of `?include` — an **eager monomorphic to-one** (`BelongsTo`/
 * `MorphTo`, or a `withData()` override) — for an Eloquent page ({@see preloadEagerLinkage()}).
 * Core never consults the load-state seam for an eager relation, so without this an Eloquent
 * collection would lazy-load that to-one once per parent just to emit identifiers (the N+1
 * this batcher eliminates). It rides the SAME batched fast path + `setRelation`
 * and does not recurse; it is inert for the in-memory witness (whose value is already in
 * memory) so the two providers stay byte-identical.
 *
 * It honours the three include safeguards, resolved once against the ROOT
 * resource and threaded unchanged through the recursion: it never batches a non-includable
 * relation, never descends past the effective max include depth, and never batches a path
 * the root resource's allowed-include-paths whitelist excludes. A request that violates any
 * of these `400`s in core before this runs, so this is belt and braces — and the recursion
 * is bounded by the same effective depth so a mutual default-include cycle terminates here.
 *
 * A `MorphTo` declared with `identifiedBy()` renders its linkage from the pair its parent stores.
 * Its targets load through each type's own provider, one read per type for the level, batching on
 * or off, since nothing else can read them ({@see IdentifiedMorphTargets}): every type's
 * when included, and the nested include walk continues from them, otherwise only the guarded
 * types', so a hidden target's linkage renders as none.
 *
 * A computed relation (declared with `extractUsing()`) that renders at a level, included or as
 * linkage, turns on Eloquent's relationship autoloading for that level's models before any of its
 * closures run, so a closure reading `$model->relation` loads it for the whole level in one
 * query. Its closure then runs once per parent here and its value is handed to core as
 * out-of-band linkage, so the render doesn't run it again, and an included one's targets seed the
 * next level. One reaching a scoped type, read through a foreign key or a stored pair, or read
 * through a provider for its order, a filter default, a first page or pivot values keeps that
 * path, with autoloading still on. Batching off turns both off.
 *
 * The `on()` eager-load pass the bundle also runs (flattened to-one chains) is a
 * flattened-attribute concern with no declarations in this package yet, so it is a
 * documented seam here (inert without `on()`), not ported.
 */
final class RelatedIncludeBatcher
{
    /**
     * Process-wide on/off for include batching — the disable seam the conformance witness
     * toggles to prove the rendered document is identical with and without batching (and
     * that disabling it reveals the N+1). When false {@see preload()} batches nothing, so
     * every relation renders lazily, except one whose related type has its own scoping
     * provider, which still loads through it. Not readonly: the witness flips it at runtime.
     *
     * @internal a test/diagnostic seam, not part of any contract
     */
    private bool $enabled = true;

    /**
     * The first pages the last {@see preload()} cut, keyed by parent object id then relation name.
     *
     * @var array<int, array<string, RelationshipPagination>>
     */
    private array $pages = [];

    /**
     * The Relationship Queries pages of the primary resources the current {@see preload()}
     * descends into instead of loading them again.
     */
    private ?RelationshipLinkageInterface $windowed = null;

    /**
     * The depth cap the current {@see preload()} walks a polymorphic page to, the smallest
     * of the types it may hold, or `false` to read the root type's own.
     */
    private int|false|null $unionDepth = false;

    /**
     * The resources the include walk visited since {@see forgetLoaded()}, keyed by type then
     * object id.
     *
     * @var array<string, array<int, object>>
     */
    private array $loaded = [];

    private readonly ForeignKeyReads $foreignKeys;

    private readonly ComputedRelationValues $computed;

    public function __construct(
        private readonly DataProviderRegistry $providers,
        private readonly TypeMetadataResolver $types,
        private readonly ScopedPolymorphicMembers $polymorphicMembers,
        private readonly IdentifiedMorphTargets $identified,
        private readonly ?IdentifiedMorphMembers $members = null,
        private readonly RelationCriteriaFactory $relationCriteria = new RelationCriteriaFactory(),
        private readonly ?ScopedToOneTargets $toOne = null,
        private readonly ?RelationshipWindowBatcher $windows = null,
        ?ForeignKeyReads $foreignKeys = null,
        ?ComputedRelationValues $computed = null,
    ) {
        $this->foreignKeys = $foreignKeys ?? new ForeignKeyReads($providers);
        $this->computed = $computed ?? new ComputedRelationValues();
    }

    /**
     * The pagination of every first page the last {@see preload()} cut, or `null` when it cut
     * none.
     */
    public function pagination(): ?WindowedRelationshipPagination
    {
        return $this->pages === [] ? null : new WindowedRelationshipPagination($this->pages);
    }

    /**
     * The resources of `$type` the include walk visited since {@see forgetLoaded()}, at any
     * level: the parents a pivot read batches over.
     *
     * @return list<object>
     */
    public function loaded(string $type): array
    {
        return \array_values($this->loaded[$type] ?? []);
    }

    /**
     * Forgets the resources the include walk visited, so a long-lived batcher holds none of
     * an earlier request's.
     */
    public function forgetLoaded(): void
    {
        $this->loaded = [];
    }

    /**
     * Disables include batching process-wide (the witness's cold-read seam). Batching is a
     * pure optimization, so turning it off only changes HOW includes are loaded (lazily),
     * never WHAT is rendered.
     *
     * @internal
     */
    public function disable(): void
    {
        $this->enabled = false;
    }

    /**
     * Re-enables include batching process-wide (restores the default).
     *
     * @internal
     */
    public function enable(): void
    {
        $this->enabled = true;
    }

    /**
     * Batch-loads the effective include tree rooted at the `$type` entities in
     * `$entities`, recursing one level per `.`-separated include segment, and returns the
     * out-of-band linkage the walk loaded: every rendered to-many cut to its first page, and
     * every rendered relation whose related type is served by its own scoping provider (see
     * {@see DataProviderRegistry::scopedRelatedProvider()}). `null` when there is none.
     *
     * Those scoped relations are loaded through the related type's provider whether batching is
     * enabled or not, included or only rendered as linkage: the related endpoint reads them
     * that way, and nothing else may show more. A polymorphic relation reaching a scoped type
     * has no such read, so rendering its members is refused rather than read off the parent.
     *
     * `$windowed` supplies the Relationship Queries pages already windowed for the primary
     * resources: those pages are what renders, so the walk descends into them instead of
     * loading the relation again. `$candidateTypes`, the types a polymorphic page may hold,
     * caps the walk at the smallest of their depth caps, as core renders such a page.
     *
     * @param iterable<object>  $entities
     * @param list<string>|null $candidateTypes
     */
    public function preload(
        Server $server,
        iterable $entities,
        string $type,
        JsonApiRequestInterface $request,
        ?RelationshipLinkageInterface $windowed = null,
        ?array $candidateTypes = null,
    ): ?WindowedRelationshipLinkage {
        $this->pages = [];
        $this->windowed = $windowed;
        $this->unionDepth = $candidateTypes === null ? false : $this->smallestMaxDepth($candidateTypes, $server);
        $this->windows?->forget();

        $linkages = [];
        $reach = [];
        try {
            $this->preloadLevel($server, $this->materialize($entities), $type, $request, '', null, null, false, $this->enabled, $linkages, $reach);
        } finally {
            $this->windowed = null;
            $this->unionDepth = false;
        }

        return $linkages === [] ? null : new WindowedRelationshipLinkage($linkages);
    }

    /**
     * One level of {@see preload()}.
     *
     * @param list<object>                                                            $entities
     * @param ?int                                                                    $maxDepth     the effective include-depth cap resolved at the root (null = unlimited)
     * @param list<string>|null                                                       $allowedPaths the root resource's allowed-include-paths whitelist (null = unrestricted)
     * @param bool                                                                    $batch        whether trusted relations at this level are batch-loaded
     * @param array<int, array<string, RelationshipLinkage|ToOneRelationshipLinkage>> $linkages     the scoped linkage collected so far
     * @param array<string, bool>                                                     $reach        memo for {@see reachesScopedRelation()}
     */
    private function preloadLevel(
        Server $server,
        array $entities,
        string $type,
        JsonApiRequestInterface $request,
        string $basePath,
        ?int $maxDepth,
        ?array $allowedPaths,
        bool $rootResolved,
        bool $batch,
        array &$linkages,
        array &$reach,
    ): void {
        if ($entities === [] || !$server->hasSerializerFor($type)) {
            return;
        }

        foreach ($entities as $entity) {
            $this->loaded[$type][\spl_object_id($entity)] = $entity;
        }

        $relations = $this->types->readableRelationsFor($server, $type, $request);
        if ($relations === []) {
            return;
        }

        $serializer = $server->serializerFor($type);

        // Resolve the root-scoped safeguards once: the effective depth cap and the
        // allowed-include-paths whitelist. Both ride the recursion unchanged — they are a
        // property of the root resource.
        if (!$rootResolved) {
            $maxDepth = $this->unionDepth === false ? $this->effectiveMaxDepth($serializer, $server) : $this->unionDepth;
            $allowedPaths = $serializer instanceof IncludeControlsInterface
                ? $serializer->getAllowedIncludePaths()
                : null;
        }

        $resource = $this->types->resourceFor($server, $type);
        $defaults = $resource === null
            ? []
            : \array_flip($resource->getDefaultIncludedRelationships($entities[0]));

        // A relation in the effective ?include tree — includable, requested-or-default,
        // within the depth cap AND the allowed-paths whitelist (each resolved once off
        // the first entity as the representative; the transformer stays the per-object
        // rendering authority) — is loaded AND recursed into for nested includes.
        $includes = [];
        foreach ($relations as $relation) {
            $childPath = $basePath === '' ? $relation->name() : $basePath . '.' . $relation->name();
            $includes[$relation->name()] = $relation->isIncludableFor($request, $entities[0])
                && $request->isIncludedRelationship($basePath, $relation->name(), $defaults)
                && ($maxDepth === null || (\substr_count($childPath, '.') + 1) <= $maxDepth)
                && ($allowedPaths === null || \in_array($childPath, $allowedPaths, true));
        }

        // The parents whose data the authorizer lets the caller see, as the render decides: a
        // relation withheld from a parent loads nothing for it and runs no closure on it.
        $authorizer = $server->relationAuthorizer();
        $readable = [];
        foreach ($relations as $relation) {
            $readable[$relation->name()] = $authorizer === null
                ? $entities
                : \array_values(\array_filter($entities, static fn(object $entity): bool => $authorizer->canReadRelationship($entity, $relation, $request)));
        }

        // Decided before any closure runs, since a relation the closures load reports loaded.
        $computed = $batch ? $this->renderingComputed($server, $readable, $type, $relations, $request, $includes) : [];
        if ($computed !== []) {
            self::autoloadRelations($entities);
        }

        foreach ($relations as $relation) {
            $childPath = $basePath === '' ? $relation->name() : $basePath . '.' . $relation->name();
            $included = $includes[$relation->name()];
            $parents = $readable[$relation->name()];
            if ($parents === []) {
                continue;
            }

            if (IdentifiedMorphTargets::identifies($relation)) {
                if (!$included) {
                    $this->identified->load($parents, $relation, $request, $this->identified->guardedTypes($relation, $parents[0]));

                    continue;
                }

                foreach ($this->identified->load($parents, $relation, $request) as $targetType => $targets) {
                    $this->preloadLevel($server, $targets, $targetType, $request, $childPath, $maxDepth, $allowedPaths, true, $batch, $linkages, $reach);
                }

                continue;
            }

            // A paginated to-many whose linkage renders holds its first page, read the way its
            // related endpoint reads it; one the Relationship Queries window already paged at
            // the primary level renders that page.
            if ($relation->isToMany() && !IdentifiedMorphMembers::identifies($relation)) {
                $windowedTargets = $basePath === '' ? $this->windowedTargets($server, $parents, $relation, $request) : null;
                if ($windowedTargets === null) {
                    $rendering = match (true) {
                        $included => $parents,
                        !self::rendersField($request, $type, $relation) => [],
                        default => \array_values(\array_filter($parents, fn(object $entity): bool => $this->rendersData($server, $entity, $relation))),
                    };
                    $windowedTargets = $rendering === [] ? null : $this->loadFirstPages($server, $type, $rendering, $relation, $request, $basePath === '', $linkages);
                }

                if ($windowedTargets !== null) {
                    if ($included) {
                        foreach ($windowedTargets as $targetType => $targets) {
                            $this->preloadLevel($server, $targets, $targetType, $request, $childPath, $maxDepth, $allowedPaths, true, $batch, $linkages, $reach);
                        }
                    }

                    continue;
                }

                // The model never holds a relation read through a foreign key or another type's
                // link rows, so one whose linkage doesn't render has nothing to load.
                if ($this->foreignKeys->reads($relation) || InverseRelations::reads($relation)) {
                    continue;
                }
            }

            // An identified MorphToMany admits each scoped type's pairs for its linkage, and loads
            // every member's row, one read per type, when it is included. One with a paginator
            // renders its first page.
            if ($this->members !== null && IdentifiedMorphMembers::identifies($relation)) {
                // A queried relation renders no linkage here and can't be included.
                if ($relation->isQueried() || (!$included && !self::rendersField($request, $type, $relation))) {
                    continue;
                }

                $renders = $included || $this->rendersData($server, $parents[0], $relation);
                if ($renders) {
                    $this->loadLinkRows($parents, $relation);
                }

                $paginator = $renders ? $server->linkagePaginator($relation) : null;
                if ($paginator !== null) {
                    foreach ($this->loadIdentifiedFirstPages($server, $this->members, $type, $parents, $relation, $paginator, $request, $included, $basePath === '') as $targetType => $targets) {
                        if ($included) {
                            $this->preloadLevel($server, $targets, $targetType, $request, $childPath, $maxDepth, $allowedPaths, true, $batch, $linkages, $reach);
                        }
                    }

                    continue;
                }

                foreach ($this->members->load($parents, $relation, $request, $included, $type) as $targetType => $targets) {
                    if ($included) {
                        $this->preloadLevel($server, $targets, $targetType, $request, $childPath, $maxDepth, $allowedPaths, true, $batch, $linkages, $reach);
                    }
                }

                continue;
            }

            if ($this->toOne !== null && !$relation->isToMany() && Polymorphism::isMonomorphic($relation)
                && ($this->foreignKeys->reads($relation) || $this->providers->relatesToScopedType($type, $relation))) {
                $this->loadScopedToOne($server, $this->toOne, $parents, $type, $relation, $request, $childPath, $maxDepth, $allowedPaths, $included, $batch, $linkages, $reach);

                continue;
            }

            if ($relation->isToMany() && $this->providers->relatesToScopedType($type, $relation)) {
                $targets = $this->loadScoped($server, $parents, $type, $relation, $request, $included, $linkages);
                if ($included) {
                    foreach ($targets as $targetType => $typed) {
                        $this->preloadLevel($server, $typed, $targetType, $request, $childPath, $maxDepth, $allowedPaths, true, $batch, $linkages, $reach);
                    }
                }

                continue;
            }

            if (\array_key_exists($relation->name(), $computed) && $this->suppliesComputed($server, $type, $parents[0], $relation, $request)) {
                $targets = $this->supplyComputed($computed[$relation->name()], $relation, $request, $linkages);
                if ($included) {
                    foreach ($this->byType($server, $relation, $targets) as $targetType => $typed) {
                        $this->preloadLevel($server, $typed, $targetType, $request, $childPath, $maxDepth, $allowedPaths, true, $batch, $linkages, $reach);
                    }
                }

                continue;
            }

            if ($included) {
                $this->loadRelation($server, $parents, $type, $relation, $request, $childPath, $maxDepth, $allowedPaths, $batch, $linkages, $reach);

                continue;
            }

            // A relation the sparse fieldset leaves out renders no linkage to load, unless it
            // is declared notSparseField().
            if (!self::rendersField($request, $type, $relation)) {
                continue;
            }

            // A to-many with a read order renders its linkage in that order wherever it renders,
            // so it loads ordered whether batching is on or not.
            if ($this->ordersLinkage($server, $type, $parents[0], $relation, $request)) {
                $rendering = \array_values(\array_filter($parents, fn(object $entity): bool => $this->rendersData($server, $entity, $relation)));
                // A computed relation has no relation method to batch, so its provider reads it in order.
                if ($rendering !== [] && (!$batch || ComputedRelationValues::computes($relation) || $this->executeLoad($server, $rendering, $type, $relation, $request, $linkages) === null)) {
                    $this->loadOrdered($server, $rendering, $type, $relation, $request, $linkages);
                }

                continue;
            }

            // Otherwise the relation is not expanded into the compound document — but an
            // EAGER monomorphic to-one (BelongsTo/MorphTo, or a withData() override) still
            // emits its linkage `data` on every read regardless of ?include. Core never
            // consults the load-state seam for an eager relation, so on an Eloquent page that
            // is one lazy round-trip PER PARENT just to serialize identifiers — the N+1 the
            // batcher sets out to eliminate ("preload via setRelation BEFORE any readValue").
            // Preload it through the SAME batched fast path so the linkage renders from the
            // loaded relation in ONE query for the whole page.
            if ($batch) {
                $this->preloadEagerLinkage($server, $parents, $type, $relation, $request, $linkages);
            }
        }
    }

    /**
     * The members of a primary-level to-many the Relationship Queries window already supplies,
     * by type, or `null` when it is not windowed for every one of `$entities`.
     *
     * @param list<object> $entities
     *
     * @return array<string, list<object>>|null
     */
    private function windowedTargets(Server $server, array $entities, RelationInterface $relation, JsonApiRequestInterface $request): ?array
    {
        if ($this->windowed === null) {
            return null;
        }

        $targets = [];
        foreach ($entities as $entity) {
            $linkage = $this->windowed->linkageForRelationship($entity, $relation, $request);
            if ($linkage === null) {
                return null;
            }

            foreach (\is_iterable($linkage->data) ? $linkage->data : [] as $member) {
                if (\is_object($member)) {
                    $targets[] = $member;
                }
            }
        }

        return $this->byType($server, $relation, $targets);
    }

    /**
     * Cuts a to-many `$relation` to its first page for each of `$entities` and supplies each
     * page's members and pagination, returning the loaded targets by type, or `null` when the
     * relation has no page to cut ({@see RelationshipWindowBatcher::firstPages()}).
     *
     * @param list<object>                                                            $entities
     * @param array<int, array<string, RelationshipLinkage|ToOneRelationshipLinkage>> $linkages
     *
     * @return array<string, list<object>>|null
     */
    private function loadFirstPages(Server $server, string $type, array $entities, RelationInterface $relation, JsonApiRequestInterface $request, bool $root, array &$linkages): ?array
    {
        // A primary-level relation the window left alone still takes the request's relatedQuery.
        $relatedQuery = $root && $request->isProfileRequested(RelationshipQueriesProfile::URI) ? $request->getRelatedQuery($relation->name()) : null;
        $pages = $this->windows?->firstPages($server, $type, $entities, $relation, $request, $relatedQuery, $root);
        if ($pages === null) {
            return null;
        }

        $targets = [];
        foreach ($pages as $objectId => $page) {
            $linkages[$objectId][$relation->name()] = new RelationshipLinkage($page['items']);
            if ($page['page'] !== null) {
                $this->pages[$objectId][$relation->name()] = $page['page'];
            }
            foreach ($page['items'] as $item) {
                $targets[] = $item;
            }
        }

        return $this->byType($server, $relation, $targets);
    }

    /**
     * Cuts an identified `MorphToMany` to its first page under `$paginator` for each of
     * `$entities`, its members supplied through {@see IdentifiedMorphMembers}, and returns the
     * rows it loaded by type: every page member's when `$rows`, none otherwise.
     *
     * @param list<object> $entities
     *
     * @return array<string, list<object>>
     */
    private function loadIdentifiedFirstPages(Server $server, IdentifiedMorphMembers $members, string $type, array $entities, MorphToMany $relation, PaginatorInterface $paginator, JsonApiRequestInterface $request, bool $rows, bool $root): array
    {
        $pageRequest = RelationshipPagination::firstPageRequest($request);
        $paginator = $paginator->resolve($pageRequest);
        $counted = !$paginator instanceof CursorPaginator
            && ($paginator->wantsCount() || ($root && $relation->isCountable() && $request->countsRelationship($relation->name())));
        $queryString = (new RelatedQuery())->toPlainQueryString(counted: $counted && !$paginator->wantsCount());
        $criteria = new CollectionCriteria(
            new QueryParameters(fields: [], includes: [], sort: [], filter: [], pagination: $pageRequest->getPagination()),
            window: $paginator->window($pageRequest),
            wantsCount: $counted,
            request: $pageRequest,
        );

        $targets = [];
        foreach ($members->firstPages($server, $entities, $relation, $criteria, $request, $rows, $type) as $index => $result) {
            $page = [];
            foreach ($result->items as $member) {
                if ($member instanceof IdentifiedMember) {
                    $page[] = $member;
                    if ($member->target !== null) {
                        $targets[$member->type][\spl_object_id($member->target)] = $member->target;
                    }
                }
            }

            $this->pages[\spl_object_id($entities[$index])][$relation->name()] = RelationshipPagination::firstPage($paginator, $pageRequest, $page, $result, $counted, $queryString);
        }

        return \array_map(\array_values(...), $targets);
    }

    /**
     * `$targets` without repeats, grouped by the type each renders as.
     *
     * @param list<object> $targets
     *
     * @return array<string, list<object>>
     */
    private function byType(Server $server, RelationInterface $relation, array $targets): array
    {
        $relatedTypes = $relation->relatedTypes();
        $byType = [];
        foreach ($targets as $target) {
            $targetType = \count($relatedTypes) === 1 ? $relatedTypes[0] : $relation->resolveSerializer($target, $server)?->getType($target);
            if ($targetType !== null) {
                $byType[$targetType][\spl_object_id($target)] = $target;
            }
        }

        return \array_map(\array_values(...), $byType);
    }

    /**
     * Loads a to-many whose related type is served by its own scoping provider through that
     * provider, for every parent that renders the relation's data: all of them when it is
     * included, otherwise those whose linkage renders anyway. One batch answers the level, and a
     * parent it leaves out takes one {@see DataProviderInterface::fetchRelatedCollection()}, the
     * related endpoint's read ({@see DataProviderRegistry::fetchRelatedBatch()}). Each parent's members
     * go into `$linkages` for out-of-band rendering, never onto the parent, which may be a
     * shared in-memory object. Returns the loaded members of an included relation.
     *
     * A polymorphic relation has no single provider to load through, so its members are loaded
     * off each parent as the candidates and narrowed per member type through each scoped type's
     * provider, in one lookup per type for the whole level ({@see ScopedPolymorphicMembers}).
     *
     * @param list<object>                                                            $entities
     * @param array<int, array<string, RelationshipLinkage|ToOneRelationshipLinkage>> $linkages
     *
     * @return array<string, list<object>> the loaded members of an included relation, by type
     */
    private function loadScoped(
        Server $server,
        array $entities,
        string $type,
        RelationInterface $relation,
        JsonApiRequestInterface $request,
        bool $included,
        array &$linkages,
    ): array {
        $relatedTypes = $relation->relatedTypes();
        $rendering = $included
            ? $entities
            : \array_values(\array_filter($entities, fn(object $entity): bool => $this->rendersData($server, $entity, $relation)));

        if ($rendering === []) {
            return [];
        }

        if (\count($relatedTypes) !== 1) {
            $candidates = [];
            foreach ($rendering as $entity) {
                $value = $this->computed->read($entity, $relation, $request);
                $candidates[\spl_object_id($entity)] = \is_iterable($value) ? $value : [];
            }

            $targets = [];
            foreach ($this->polymorphicMembers->narrow($server, $type, $relation, $candidates) as $objectId => $items) {
                $linkages[$objectId][$relation->name()] = new RelationshipLinkage($items);
                foreach ($items as $item) {
                    $memberType = $relation->resolveSerializer($item, $server)?->getType($item);
                    if ($memberType !== null) {
                        $targets[$memberType][] = $item;
                    }
                }
            }

            return $targets;
        }

        $provider = $this->providers->scopedRelatedProvider($type, $relatedTypes[0]);
        \assert($provider !== null);

        $criteria = $relation->isToMany()
            ? $this->linkageCriteria($server, $type, $provider, $entities[0], $relation, $request)
            : $this->plainIncludeCriteria($request);
        $serializer = $server->serializerFor($type);
        $batch = $this->providers->fetchRelatedBatch($type, $rendering, $relation, $criteria, $request, static fn(object $entity): string => $serializer->getId($entity));
        $targets = [];
        foreach ($rendering as $entity) {
            $items = $this->itemsOf($batch->for($serializer->getId($entity)));
            $linkages[\spl_object_id($entity)][$relation->name()] = new RelationshipLinkage($items);
            foreach ($items as $item) {
                $targets[$relatedTypes[0]][] = $item;
            }
        }

        return $targets;
    }

    /**
     * Loads a monomorphic to-one whose related type is served by its own scoping provider through
     * that provider's batch, for every parent that renders it: all of them when it is included,
     * otherwise those whose linkage renders anyway ({@see ScopedToOneTargets::load()}). An
     * included relation's batched targets seed the next level. A parent the batch did not answer
     * loads the way any other to-one does.
     *
     * @param list<object>                                                            $entities
     * @param ?int                                                                    $maxDepth
     * @param list<string>|null                                                       $allowedPaths
     * @param array<int, array<string, RelationshipLinkage|ToOneRelationshipLinkage>> $linkages
     * @param array<string, bool>                                                     $reach
     */
    private function loadScopedToOne(
        Server $server,
        ScopedToOneTargets $toOne,
        array $entities,
        string $type,
        RelationInterface $relation,
        JsonApiRequestInterface $request,
        string $childPath,
        ?int $maxDepth,
        ?array $allowedPaths,
        bool $included,
        bool $batch,
        array &$linkages,
        array &$reach,
    ): void {
        // The sparse fieldset leaves it out, so nothing renders it.
        if (!$included && !self::rendersField($request, $type, $relation)) {
            return;
        }

        $rendering = $included
            ? $entities
            : \array_values(\array_filter($entities, fn(object $entity): bool => $this->rendersData($server, $entity, $relation)));
        $loaded = $rendering === [] ? null : $toOne->load($rendering, $type, $relation, $request);
        // A target read through a foreign key renders only from that read.
        $rest = match (true) {
            $this->foreignKeys->reads($relation) => [],
            $loaded === null => $entities,
            default => $loaded['unanswered'],
        };

        if ($included && $loaded !== null && $loaded['targets'] !== []) {
            $this->preloadLevel($server, $loaded['targets'], $relation->relatedTypes()[0], $request, $childPath, $maxDepth, $allowedPaths, true, $batch, $linkages, $reach);
        }

        if ($rest === []) {
            return;
        }

        // A computed target is read once through the closure and decided by the scoped check the
        // render reuses, so no provider reads the closure again.
        if (ComputedRelationValues::computes($relation)) {
            $targets = [];
            foreach ($rest as $entity) {
                $linkage = $toOne->linkageFor($entity, $relation, $request);
                $target = $linkage !== null ? $linkage->target : $this->computed->read($entity, $relation, $request);
                if ($included && \is_object($target)) {
                    $targets[] = $target;
                }
            }
            if ($targets !== []) {
                $this->preloadLevel($server, $targets, $relation->relatedTypes()[0], $request, $childPath, $maxDepth, $allowedPaths, true, $batch, $linkages, $reach);
            }

            return;
        }

        if ($included) {
            $this->loadRelation($server, $rest, $type, $relation, $request, $childPath, $maxDepth, $allowedPaths, $batch, $linkages, $reach);
        } elseif ($batch) {
            $this->preloadEagerLinkage($server, $rest, $type, $relation, $request, $linkages);
        }
    }

    /**
     * Loads the link rows of a `MorphToMany` declared with `identifiedByRows()` for every Eloquent
     * parent of the level in one query, through the parent's relation the rows are read from in
     * memory, so its linkage doesn't read them once per parent.
     *
     * @param list<object> $entities
     */
    private function loadLinkRows(array $entities, MorphToMany $relation): void
    {
        $models = \array_values(\array_filter($entities, static fn(object $entity): bool => $entity instanceof Model));
        $method = $relation->column() ?? $relation->name();
        if ($relation->linkRowFields() === null || $models === [] || !\method_exists($models[0], $method)) {
            return;
        }

        $missing = \array_values(\array_filter($models, static fn(Model $model): bool => !$model->relationLoaded($method)));
        $eager = $missing === [] ? null : EloquentRelation::noConstraints(static fn(): mixed => $missing[0]->{$method}());
        if ($eager instanceof EloquentRelation) {
            EagerMatch::run($eager, $missing, $method);
        }
    }

    private function rendersData(Server $server, object $entity, RelationInterface $relation): bool
    {
        return LinkageRendering::rendersData($server, $entity, $relation);
    }

    /**
     * Whether a relation reachable from any of `$types` (themselves included) relates to a
     * type served by its own scoping provider, or is an identified `MorphTo`, so an unbatched
     * level must still be walked to reach it. Resolved for the whole reachable type graph at once, cycles included, and
     * memoized in `$reach` per {@see preload()} call.
     *
     * @param list<string>        $types
     * @param array<string, bool> $reach
     */
    private function reachesScopedRelation(Server $server, array $types, JsonApiRequestInterface $request, array &$reach): bool
    {
        $edges = [];
        $queue = $types;
        while ($queue !== []) {
            $type = \array_pop($queue);
            if (isset($edges[$type]) || \array_key_exists($type, $reach)) {
                continue;
            }

            $edges[$type] = [];
            $seed = false;
            foreach ($this->types->readableRelationsFor($server, $type, $request) as $relation) {
                $seed = $seed
                    || (($relation->isToMany() || ($this->toOne !== null && Polymorphism::isMonomorphic($relation)))
                        && $this->providers->relatesToScopedType($type, $relation))
                    || $this->foreignKeys->reads($relation)
                    || InverseRelations::reads($relation)
                    || IdentifiedMorphTargets::identifies($relation)
                    || IdentifiedMorphMembers::identifies($relation);
                foreach ($relation->relatedTypes() as $relatedType) {
                    $edges[$type][] = $relatedType;
                    $queue[] = $relatedType;
                }
            }
            $reach[$type] = $seed;
        }

        do {
            $changed = false;
            foreach ($edges as $type => $relatedTypes) {
                if ($reach[$type]) {
                    continue;
                }
                foreach ($relatedTypes as $relatedType) {
                    if ($reach[$relatedType] ?? false) {
                        $reach[$type] = true;
                        $changed = true;

                        break;
                    }
                }
            }
        } while ($changed);

        foreach ($types as $type) {
            if ($reach[$type] ?? false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Batch-preloads a relation that renders linkage `data` on every read but is NOT part of
     * the ?include tree — an eager monomorphic to-one — so an Eloquent page emits its
     * identifiers without a per-parent lazy load. It reuses the include fast path's batched
     * load + `setRelation` and DISCARDS the loaded targets (an eager linkage
     * preload never recurses — its targets render as identifiers, not as included resources).
     *
     * Inert unless every condition holds, so it changes only HOW an Eloquent page's eager
     * to-one linkage is loaded, never WHAT any provider renders:
     *  - the parent is an **Eloquent model** — a POPO already holds the related value in
     *    memory (the in-memory witness renders its linkage with no query), so preloading it
     *    would be pure overhead and is skipped, leaving the witness's document and its
     *    (zero) query profile untouched;
     *  - the relation is **eager** ({@see RelationInterface::emitsDataOnlyWhenLoaded()} is
     *    `false`), or renders no links ({@see LinkageRendering::rendersLinks()}), which leaves its linkage `data`
     *    to render on every read — any other lazy relation renders links-only via the load-state seam until it is
     *    `?include`d, so it is never read off the parent here;
     *  - the relation is **monomorphic** — a polymorphic to-one (`MorphTo`) has no single
     *    batching provider, so the orchestrator leaves it lazy exactly as the include path does.
     *
     * @param list<object>                                                            $entities
     * @param array<int, array<string, RelationshipLinkage|ToOneRelationshipLinkage>> $linkages
     */
    private function preloadEagerLinkage(
        Server $server,
        array $entities,
        string $type,
        RelationInterface $relation,
        JsonApiRequestInterface $request,
        array &$linkages,
    ): void {
        if (!$entities[0] instanceof Model
            || ($relation->emitsDataOnlyWhenLoaded() && LinkageRendering::rendersLinks($relation))
            || \count($relation->relatedTypes()) !== 1) {
            return;
        }

        // A to-one rendered for its linkage alone renders from a projection of the related id
        // column when its provider offers one, so no target loads.
        if ($this->projectsToOne($server, $type, $entities, $relation, $request, $linkages)) {
            return;
        }

        $this->executeLoad($server, $entities, $type, $relation, $request, $linkages);
    }

    /**
     * Supplies a to-one's linkage over `$entities` from its provider's projection of the
     * related id column ({@see ProjectsLinkageInterface}), and says whether it did. It
     * doesn't when the relation reads through a foreign key or a closure, resolves identifier
     * meta, is read through by an `on()` attribute, or reaches a type whose rows are checked
     * one by one or whose serializer renders meta of its own, since each of those needs the
     * targets.
     *
     * @param list<object>                                                            $entities
     * @param array<int, array<string, RelationshipLinkage|ToOneRelationshipLinkage>> $linkages
     */
    private function projectsToOne(Server $server, string $type, array $entities, RelationInterface $relation, JsonApiRequestInterface $request, array &$linkages): bool
    {
        $relatedType = $relation->relatedTypes()[0] ?? null;
        if ($relation->isToMany() || $relatedType === null || !$this->providers->supportsType($relatedType) || !$server->hasSerializerFor($relatedType)) {
            return false;
        }

        $provider = $this->providers->forType($relatedType);
        if (!$provider instanceof ProjectsLinkageInterface || $this->foreignKeys->reads($relation) || ComputedRelationValues::computes($relation)) {
            return false;
        }
        if (($relation instanceof HookedRelationInterface && $relation->resolvesIdentifierMeta())
            || $this->identified->gatesRows($relation, $relatedType, $entities[0])
            || !self::rendersNoMeta($server->serializerFor($relatedType))
            || self::readThrough($server, $type, $relation)) {
            return false;
        }

        $projected = $provider->projectToOneLinkage($type, $entities, $relation, $relatedType, $request);
        if ($projected === null) {
            return false;
        }

        foreach ($entities as $entity) {
            $wireId = $projected[\spl_object_id($entity)] ?? null;
            $linkages[\spl_object_id($entity)][$relation->name()] = $wireId === null
                ? ToOneRelationshipLinkage::none()
                : ToOneRelationshipLinkage::identified(new IdentifiedMember($relatedType, $wireId));
        }

        return true;
    }

    /**
     * Whether `$serializer` renders no meta of its own for a resource, so its linkage renders
     * the same without the object.
     */
    private static function rendersNoMeta(SerializerInterface $serializer): bool
    {
        return $serializer instanceof AbstractResource
            && (new \ReflectionMethod($serializer, 'getMeta'))->getDeclaringClass()->getName() === AbstractResource::class;
    }

    /**
     * Whether a field of `$type` reads through `$relation` with `on()`, which needs its target.
     */
    private static function readThrough(Server $server, string $type, RelationInterface $relation): bool
    {
        $resource = $server->hasSerializerFor($type) ? $server->serializerFor($type) : null;
        foreach ($resource instanceof AbstractResource ? $resource->allFields() : [] as $field) {
            if ($field->relatedVia() === $relation->name()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Loads a single included relation across `$entities` and recurses into the loaded
     * targets for nested includes. With batching on, a monomorphic relation is batch-loaded
     * (through {@see executeLoad()}). Otherwise the relation renders lazily, and its targets are
     * only read off the parents here when a scoped relation is reachable below them, so that
     * level is still scoped; a polymorphic relation's targets are grouped by their own type.
     *
     * @param list<object>                                                            $entities
     * @param ?int                                                                    $maxDepth     the effective include-depth cap (null = unlimited)
     * @param list<string>|null                                                       $allowedPaths the root resource's allowed-include-paths whitelist (null = unrestricted)
     * @param array<int, array<string, RelationshipLinkage|ToOneRelationshipLinkage>> $linkages
     * @param array<string, bool>                                                     $reach
     */
    private function loadRelation(
        Server $server,
        array $entities,
        string $type,
        RelationInterface $relation,
        JsonApiRequestInterface $request,
        string $childPath,
        ?int $maxDepth,
        ?array $allowedPaths,
        bool $batch,
        array &$linkages,
        array &$reach,
    ): void {
        $relatedTypes = $relation->relatedTypes();
        $monomorphic = \count($relatedTypes) === 1;

        $computed = ComputedRelationValues::computes($relation);
        $targets = $batch && $monomorphic && !$computed ? $this->executeLoad($server, $entities, $type, $relation, $request, $linkages) : null;
        if ($targets === null && $this->ordersLinkage($server, $type, $entities[0], $relation, $request)) {
            $ordered = $this->loadOrdered($server, $entities, $type, $relation, $request, $linkages);
            // A computed relation's ordered members seed the next level, read once.
            $targets = $computed && $batch ? $ordered : null;
        }
        if ($targets !== null) {
            // Thread the root-scoped safeguards into the next level unchanged.
            $this->preloadLevel($server, $targets, $relatedTypes[0], $request, $childPath, $maxDepth, $allowedPaths, true, $batch, $linkages, $reach);

            return;
        }

        if (!$this->reachesScopedRelation($server, $relatedTypes, $request, $reach)) {
            return;
        }

        $byType = [];
        foreach ($entities as $entity) {
            foreach ($this->readTargets($entity, $relation, $request) as $target) {
                $targetType = $monomorphic ? $relatedTypes[0] : $relation->resolveSerializer($target, $server)?->getType($target);
                if ($targetType !== null) {
                    $byType[$targetType][] = $target;
                }
            }
        }

        foreach ($byType as $targetType => $targets) {
            $this->preloadLevel($server, $targets, $targetType, $request, $childPath, $maxDepth, $allowedPaths, true, $batch && $monomorphic, $linkages, $reach);
        }
    }

    /**
     * The related object(s) `$relation` holds on `$entity`, read the way the render reads them.
     *
     * @return list<object>
     */
    private function readTargets(object $entity, RelationInterface $relation, JsonApiRequestInterface $request): array
    {
        $value = $this->computed->read($entity, $relation, $request);

        if (\is_object($value) && !\is_iterable($value)) {
            return [$value];
        }

        if (!\is_iterable($value)) {
            return [];
        }

        $targets = [];
        foreach ($value as $target) {
            if (\is_object($target)) {
                $targets[] = $target;
            }
        }

        return $targets;
    }

    /**
     * Batch-loads `$relation` across `$entities` through the PRIMARY type's provider in
     * PLAIN-INCLUDE (fast-path) mode — an empty filter/sort criteria with a NULL window
     * loads the WHOLE related set per parent — and returns the flat list of targets every
     * parent renders (to seed a nested include level). Returns `null` when the relation cannot
     * be batched (a polymorphic relation, or a related type with no batching provider), so the
     * relation renders lazily.
     *
     * A parent the batch loaded renders the batched value: an Eloquent model takes it as its
     * loaded relation, any other object gets it as linkage for this request in `$linkages`,
     * never written onto the object, which may be a record every request shares. A parent the
     * batch did not load, every parent of a provider that does not batch, renders its own
     * relation, and that is what seeds the next level for it.
     *
     * @param list<object>                                                            $entities
     * @param array<int, array<string, RelationshipLinkage|ToOneRelationshipLinkage>> $linkages
     *
     * @return list<object>|null the targets, or `null` when the relation cannot be batched
     */
    private function executeLoad(
        Server $server,
        array $entities,
        string $type,
        RelationInterface $relation,
        JsonApiRequestInterface $request,
        array &$linkages,
    ): ?array {
        $relatedTypes = $relation->relatedTypes();
        if (\count($relatedTypes) !== 1
            || !$this->providers->supportsType($relatedTypes[0])
            || !$this->providers->supportsType($type)) {
            return null;
        }

        $column = $relation->column() ?? $relation->name();

        // A relation over a column a plain object does not carry (a computed `extractUsing`
        // view) renders lazily.
        if (!$this->carriesColumn($entities[0], $column)) {
            return null;
        }

        $provider = $this->providers->forType($type);
        $criteria = $relation->isToMany()
            ? $this->linkageCriteria($server, $type, $provider, $entities[0], $relation, $request)
            : $this->plainIncludeCriteria($request);
        $batch = $provider->fetchRelatedCollectionBatch($type, $entities, $relation, $criteria, $request);
        $outOfBand = $relation->isToMany() && ($criteria->defaultSort !== [] || FilterDefaults::apply([], $criteria->filters) !== []);

        $serializer = $server->serializerFor($type);

        $targets = [];
        foreach ($entities as $entity) {
            $wireId = $serializer->getId($entity);
            if (!$batch->has($wireId)) {
                foreach ($this->readTargets($entity, $relation, $request) as $target) {
                    $targets[] = $target;
                }

                continue;
            }

            $result = $batch->for($wireId);
            $this->providers->rememberPivotMap($type, $relation, $entity, $result);
            $items = $this->itemsOf($result);
            $this->hold($entity, $relation, $column, $items, $linkages, $outOfBand);
            foreach ($items as $target) {
                $targets[] = $target;
            }
        }

        return $targets;
    }

    /**
     * Makes a parent render its batched related value. An Eloquent model takes
     * {@see Model::setRelation()} (a to-many wrapped in an {@see EloquentCollection}, a to-one
     * the single model or `null`), the same write its own lazy load makes, so `relationLoaded()`
     * is true and the load-state seam reports loaded. Any other object gets the
     * value as out-of-band linkage in `$linkages` and is left as it is. A to-many read through
     * its provider for its order or a filter default renders from out-of-band linkage on a model
     * too, since the server's load state never reports such a relation loaded.
     *
     * @param list<object>                                                            $loaded
     * @param array<int, array<string, RelationshipLinkage|ToOneRelationshipLinkage>> $linkages
     */
    private function hold(object $entity, RelationInterface $relation, string $column, array $loaded, array &$linkages, bool $outOfBand = false): void
    {
        if ($entity instanceof Model) {
            if ($relation->isToMany()) {
                /** @var list<Model> $models */
                $models = $loaded;
                $entity->setRelation($column, new EloquentCollection($models));
                if ($outOfBand) {
                    $linkages[\spl_object_id($entity)][$relation->name()] = new RelationshipLinkage($loaded);
                }
            } else {
                $entity->setRelation($column, $loaded[0] ?? null);
            }

            return;
        }

        $linkages[\spl_object_id($entity)][$relation->name()] = $relation->isToMany()
            ? new RelationshipLinkage($loaded)
            : ($loaded === [] ? ToOneRelationshipLinkage::none() : ToOneRelationshipLinkage::to($loaded[0]));
    }

    /**
     * The parents each computed relation of the level renders data for, keyed by relation name:
     * every parent when it is included, otherwise those whose linkage renders anyway. A relation
     * that renders for none is left out. A computed relation is one declared with
     * `extractUsing()`, other than one whose linkage comes from a stored pair or a foreign key.
     *
     * @param array<string, list<object>> $readable  the parents each relation is readable on, by name
     * @param list<RelationInterface>     $relations
     * @param array<string, bool>         $includes  whether each relation is included, by name
     *
     * @return array<string, non-empty-list<object>>
     */
    private function renderingComputed(Server $server, array $readable, string $type, array $relations, JsonApiRequestInterface $request, array $includes): array
    {
        $computed = [];
        foreach ($relations as $relation) {
            $entities = $readable[$relation->name()] ?? [];
            if ($entities === [] || !ComputedRelationValues::computes($relation)
                || IdentifiedMorphTargets::identifies($relation)
                || IdentifiedMorphMembers::identifies($relation)
                || $this->foreignKeys->reads($relation)) {
                continue;
            }

            $rendering = match (true) {
                $includes[$relation->name()] ?? false => $entities,
                !self::rendersField($request, $type, $relation) => [],
                default => \array_values(\array_filter($entities, fn(object $entity): bool => $this->rendersData($server, $entity, $relation))),
            };
            if ($rendering !== []) {
                $computed[$relation->name()] = $rendering;
            }
        }

        return $computed;
    }

    /**
     * Turns on Eloquent's relationship autoloading for the models among `$entities`, one
     * collection per class, so the first lazy relation a computed relation's closure reads on
     * one of them loads it for all of them in one query. A model that already has an autoload
     * callback keeps it. Laravel has no public way to turn it off, so it stays on for the
     * request.
     *
     * @param list<object> $entities
     */
    private static function autoloadRelations(array $entities): void
    {
        $byClass = [];
        foreach ($entities as $entity) {
            if ($entity instanceof Model && !$entity->hasRelationAutoloadCallback()) {
                $byClass[$entity::class][] = $entity;
            }
        }

        foreach ($byClass as $models) {
            (new EloquentCollection($models))->withRelationshipAutoloading();
        }
    }

    /**
     * Whether a computed relation's closure value is handed to core as out-of-band linkage. One
     * whose members are read through a provider for their order, a filter default or a first
     * page, or that renders pivot values, keeps that read.
     */
    private function suppliesComputed(Server $server, string $type, object $entity, RelationInterface $relation, JsonApiRequestInterface $request): bool
    {
        if ($relation instanceof PivotRelationInterface && ($relation->pivotFields() !== [] || $relation->pivotAdditionalProperties() !== null)) {
            return false;
        }

        return !$relation->isToMany()
            || ($server->linkagePaginator($relation) === null && !$this->ordersLinkage($server, $type, $entity, $relation, $request));
    }

    /**
     * Runs a computed relation's closure once for each of `$entities` and hands its value to
     * core as out-of-band linkage, so the render doesn't run it again. A to-one renders its
     * object, or none for `null`; a value that is neither is left for core to read. Returns the
     * targets, to seed the next level.
     *
     * @param list<object>                                                            $entities
     * @param array<int, array<string, RelationshipLinkage|ToOneRelationshipLinkage>> $linkages
     *
     * @return list<object>
     */
    private function supplyComputed(array $entities, RelationInterface $relation, JsonApiRequestInterface $request, array &$linkages): array
    {
        $targets = [];
        foreach ($entities as $entity) {
            $value = $this->computed->read($entity, $relation, $request);
            if ($relation->isToMany()) {
                $items = [];
                foreach (\is_iterable($value) ? $value : [] as $item) {
                    if (\is_object($item)) {
                        $items[] = $item;
                        $targets[] = $item;
                    }
                }
                $linkages[\spl_object_id($entity)][$relation->name()] = new RelationshipLinkage($items);

                continue;
            }

            if ($value === null) {
                $linkages[\spl_object_id($entity)][$relation->name()] = ToOneRelationshipLinkage::none();
            } elseif (\is_object($value)) {
                $linkages[\spl_object_id($entity)][$relation->name()] = ToOneRelationshipLinkage::to($value);
                $targets[] = $value;
            }
        }

        return $targets;
    }

    /**
     * Whether `$entity` carries `$column` as a relation: an Eloquent model (always), a
     * declared property, a `setX()` method, explicit dynamic-property support, or an
     * {@see \ArrayAccess}. False for a relation exposed over a column a plain object does not
     * carry (a computed `extractUsing` view), which renders lazily.
     */
    private function carriesColumn(object $entity, string $column): bool
    {
        return $entity instanceof Model
            || \property_exists($entity, $column)
            || \method_exists($entity, 'set' . \ucfirst($column))
            || \method_exists($entity, '__set')
            || $entity instanceof \stdClass
            || $entity instanceof \ArrayAccess
            || (new \ReflectionClass($entity))->getAttributes(\AllowDynamicProperties::class) !== [];
    }

    /**
     * Whether `$relation`'s linkage must be read through its provider to list the members
     * its endpoints serve: a monomorphic to-many whose related type has a provider, with a
     * read order, its own or the related type's, or a filter default its related endpoint
     * folds in.
     */
    private function ordersLinkage(Server $server, string $type, object $entity, RelationInterface $relation, JsonApiRequestInterface $request): bool
    {
        $relatedTypes = $relation->relatedTypes();
        if (!$relation->isToMany() || \count($relatedTypes) !== 1 || !$this->providers->supportsType($relatedTypes[0]) || !$this->providers->supportsType($type)) {
            return false;
        }

        $criteria = $this->linkageCriteria($server, $type, $this->providers->forType($type), $entity, $relation, $request);

        return $criteria->defaultSort !== [] || FilterDefaults::apply([], $criteria->filters) !== [];
    }

    /**
     * Loads each of `$entities`' members of `$relation` in its read order through the related
     * type's provider, one read per parent, and hands them back as out-of-band linkage. The
     * path an ordered relation takes when the batch can't carry it. Returns every member read.
     *
     * @param list<object>                                                            $entities
     * @param array<int, array<string, RelationshipLinkage|ToOneRelationshipLinkage>> $linkages
     *
     * @return list<object>
     */
    private function loadOrdered(Server $server, array $entities, string $type, RelationInterface $relation, JsonApiRequestInterface $request, array &$linkages): array
    {
        $relatedType = $relation->relatedTypes()[0];
        $provider = $this->providers->forType($relatedType);

        $targets = [];
        foreach ($entities as $entity) {
            $criteria = $this->linkageCriteria($server, $type, $provider, $entity, $relation, $request);
            $items = $this->itemsOf($provider->fetchRelatedCollection($relatedType, $entity, $relation, $criteria, $request));
            $linkages[\spl_object_id($entity)][$relation->name()] = new RelationshipLinkage($items);
            foreach ($items as $item) {
                $targets[] = $item;
            }
        }

        return $targets;
    }

    /**
     * The criteria a to-many's linkage loads with: its whole member set, no filter, in the
     * relation's read order, with its pivot sorts when `$provider` can query the join.
     *
     * @param DataProviderInterface<object> $provider
     */
    private function linkageCriteria(Server $server, string $type, DataProviderInterface $provider, object $entity, RelationInterface $relation, JsonApiRequestInterface $request): CollectionCriteria
    {
        $relatedType = $relation->relatedTypes()[0] ?? null;

        return $this->relationCriteria->linkageCriteriaFor(
            $relatedType !== null ? $this->types->resourceFor($server, $relatedType) : null,
            $relation,
            $provider instanceof PivotAwareProviderInterface && $relatedType !== null && $provider->supportsPivot($relatedType, $relation),
            $request,
            $server,
            $type,
        );
    }

    /**
     * The plain-include (fast-path) criteria: empty filters/sorts and a NULL window, so
     * {@see DataProviderInterface::fetchRelatedCollectionBatch()} loads the WHOLE related
     * set per parent with no slice.
     */
    private function plainIncludeCriteria(JsonApiRequestInterface $request): CollectionCriteria
    {
        return new CollectionCriteria(
            new QueryParameters(
                fields: [],
                includes: [],
                sort: [],
                filter: [],
                pagination: $request->getPagination(),
            ),
            request: $request,
        );
    }

    /**
     * Materializes a {@see CollectionResult}'s items to a `list<object>`.
     *
     * @param CollectionResult<object> $result
     *
     * @return list<object>
     */
    private function itemsOf(CollectionResult $result): array
    {
        $items = \is_array($result->items)
            ? \array_values($result->items)
            : \iterator_to_array($result->items, false);

        return \array_values(\array_filter($items, static fn(mixed $item): bool => \is_object($item)));
    }

    /**
     * The effective include-depth cap for a root `$serializer` on `$server`: the
     * resource's own {@see IncludeControlsInterface::maxIncludeDepth()} override `??` the
     * server default, normalised so a non-positive value means unlimited (`null`).
     */
    private function effectiveMaxDepth(SerializerInterface $serializer, Server $server): ?int
    {
        $depth = ($serializer instanceof IncludeControlsInterface ? $serializer->maxIncludeDepth() : null)
            ?? $server->maxIncludeDepth();

        return ($depth !== null && $depth <= 0) ? null : $depth;
    }

    /**
     * The smallest include-depth cap of the registered `$types`, each its own override
     * else the server default, or the server default when none is registered.
     *
     * @param list<string> $types
     */
    private function smallestMaxDepth(array $types, Server $server): ?int
    {
        $caps = [];
        foreach ($types as $type) {
            if ($server->hasSerializerFor($type)) {
                $caps[] = $this->effectiveMaxDepth($server->serializerFor($type), $server);
            }
        }
        if ($caps === []) {
            $depth = $server->maxIncludeDepth();

            return $depth !== null && $depth <= 0 ? null : $depth;
        }

        $capped = \array_filter($caps, static fn(?int $cap): bool => $cap !== null);

        return $capped === [] ? null : \min($capped);
    }

    /**
     * Materializes `$entities` to a `list<object>`.
     *
     * @param iterable<object> $entities
     *
     * @return list<object>
     */
    private function materialize(iterable $entities): array
    {
        if (\is_array($entities)) {
            return \array_values($entities);
        }

        return \iterator_to_array($entities, false);
    }

    /**
     * Whether `fields[type]` renders the relation: it names it, or the relation is declared
     * `notSparseField()` and the fieldset isn't the empty one that renders no fields.
     */
    private static function rendersField(JsonApiRequestInterface $request, string $type, RelationInterface $relation): bool
    {
        return $request->isIncludedField($type, $relation->name())
            || (!$relation->isSparseField() && !\in_array('', $request->getIncludedFields($type), true));
    }
}
