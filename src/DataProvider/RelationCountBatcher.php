<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\DataProvider;

use haddowg\JsonApi\Operation\QueryParameters;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Filter\FilterDefaults;
use haddowg\JsonApi\Serializer\RelationshipPaginationInterface;
use haddowg\JsonApi\Serializer\SerializerInterface;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApiLaravel\Serializer\BatchedRelationshipCount;
use haddowg\JsonApiLaravel\Server\TypeMetadataResolver;

/**
 * Batches the cardinality of every `?withCount`-named countable to-many relation across an
 * already-fetched page of parents, so a collection render of `meta.total` does not N+1
 * (re-idiomized). It runs once, before render, over the page the handler
 * already materialized, and asks the provider for ONE grouped count per relation
 * ({@see DataProviderInterface::countRelated()}) rather than one count per parent.
 *
 * The requested countable relations are the intersection of the request's flat `?withCount`
 * list ({@see JsonApiRequestInterface::getCountedRelationships()}) and the type's declared
 * to-many relations marked {@see RelationInterface::isCountable()}. Core has already
 * validated `?withCount` up front (a name no rendered type counts `400`s before the handler
 * runs). On a response mixing types a name may be valid for another member type only, so a
 * name this type doesn't count is skipped and its members render no `meta.total` for it.
 *
 * Each count is over the relation's **filtered** set: the batcher builds a filters-only
 * {@see CollectionCriteria} per relation through the shared {@see RelationCriteriaFactory}
 * (the same merge the related endpoint uses) from the request's `relatedQuery[<rel>][filter]`,
 * so a `?withCount`-named relation that also carries a relatedQuery filter counts the SAME
 * set the related-collection endpoint would page. In the common no-relatedQuery case the
 * criteria is empty and the count is raw membership.
 *
 * The provider returns each relation's counts keyed by the parent's wire id; this batcher
 * resolves each parent's wire id through the primary serializer
 * ({@see \haddowg\JsonApi\Serializer\SerializerInterface::getId()}) and re-keys the result
 * by the parent's object identity, producing a {@see BatchedRelationshipCount} the handler
 * injects into core's count seam for the render pass.
 */
final class RelationCountBatcher
{
    public function __construct(
        private readonly DataProviderRegistry $providers,
        private readonly TypeMetadataResolver $types,
        private readonly RelationCriteriaFactory $relationCriteria,
        private readonly ?ScopedPolymorphicMembers $polymorphicMembers = null,
        private readonly ?IdentifiedMorphMembers $identifiedMembers = null,
        ?ForeignKeyReads $foreignKeys = null,
        ?ComputedRelationValues $computed = null,
    ) {
        $this->foreignKeys = $foreignKeys ?? new ForeignKeyReads($providers);
        $this->computed = $computed ?? new ComputedRelationValues();
    }

    private readonly ForeignKeyReads $foreignKeys;

    private readonly ComputedRelationValues $computed;

    /**
     * Builds the per-page count seam for the `?withCount`-named countable relations of
     * `$type`, or `null` when the request named none (so the handler clears the seam and
     * renders exactly as before).
     *
     * A relation whose first page `$pages` holds counted for every parent takes its totals
     * from those pages, which counted the same members, rather than counting again.
     *
     * @param list<object> $parents the already-fetched page of parents
     */
    public function batch(Server $server, string $type, array $parents, JsonApiRequestInterface $request, ?RelationshipPaginationInterface $pages = null): ?BatchedRelationshipCount
    {
        if ($parents === []) {
            return null;
        }

        $requested = $request->getCountedRelationships();
        if ($requested === []) {
            return null;
        }

        $relations = $this->countableRelations($server, $type, $requested, $request);
        if ($relations === []) {
            return null;
        }

        $serializer = $server->serializerFor($type);

        // Resolve each parent's wire id once (the provider keys its counts by it), and
        // index the parents by wire id so a provider count maps back to the object whose
        // identity the render seam keys on.
        $byWireId = [];
        foreach ($parents as $parent) {
            $byWireId[$serializer->getId($parent)][] = $parent;
        }

        $counts = [];
        foreach ($relations as $relation) {
            $paged = $pages === null ? null : $this->pagedTotals($pages, $parents, $relation, $request);
            if ($paged !== null) {
                foreach ($paged as $index => $total) {
                    $counts[\spl_object_id($parents[$index])][$relation->name()] = $total;
                }

                continue;
            }

            $provider = $this->providers->relationProviderFor($type, $relation);
            $criteria = $this->countCriteria($server, $type, $relation, $request, $provider instanceof PivotAwareProviderInterface && ($relation->relatedTypes()[0] ?? null) !== null && $provider->supportsPivot($relation->relatedTypes()[0], $relation));

            // An identified MorphToMany counts its pairs, with each scoped type admitted first.
            if ($this->identifiedMembers !== null && IdentifiedMorphMembers::identifies($relation)) {
                foreach ($this->identifiedMembers->counts($server, $parents, $relation, $request) as $index => $count) {
                    $counts[\spl_object_id($parents[$index])][$relation->name()] = $count;
                }

                continue;
            }

            $relationCounts = match (true) {
                // Counted by the related type's provider over the rows holding each parent's key.
                $this->foreignKeys->reads($relation) => $this->foreignKeys->counts($server, $type, $parents, $relation, $criteria, $request),
                $this->providers->relatesToScopedType($type, $relation) => $this->countScoped($server, $type, $parents, $relation, $criteria, $request, $serializer),
                $this->readComputed($parents, $relation, $criteria) => $this->countComputed($parents, $relation, $request, $serializer),
                default => $provider->countRelated($type, $parents, $relation, $criteria, $request),
            };
            if ($relationCounts === [] && $this->providers->readsOffModel($type, $relation)) {
                $relationCounts = $this->countOffModel($type, $parents, $relation, $criteria, $request, $serializer);
            }
            foreach ($relationCounts as $wireId => $count) {
                foreach ($byWireId[(string) $wireId] ?? [] as $parent) {
                    $counts[\spl_object_id($parent)][$relation->name()] = $count;
                }
            }
        }

        return $counts === [] ? null : new BatchedRelationshipCount($counts);
    }

    /**
     * Each parent's total of `$relation` from its counted first page in `$pages`, in `$parents`
     * order, or `null` unless every parent has one.
     *
     * @param list<object> $parents
     *
     * @return list<int>|null
     */
    private function pagedTotals(RelationshipPaginationInterface $pages, array $parents, RelationInterface $relation, JsonApiRequestInterface $request): ?array
    {
        $totals = [];
        foreach ($parents as $parent) {
            $total = $pages->paginateRelationship($parent, $relation, $request)?->total;
            if ($total === null) {
                return null;
            }
            $totals[] = $total;
        }

        return $totals;
    }

    /**
     * Counts a relation whose related type is served by its own scoping provider by fetching
     * the parents' members through that provider, in its batch and then one read per parent it
     * leaves out (the related endpoint's read), so a total never counts a row the related
     * endpoint hides. A polymorphic relation counts its members
     * narrowed per member type, as its related endpoint lists them.
     *
     * @param list<object> $parents
     *
     * @return array<string, int>
     */
    private function countScoped(
        Server $server,
        string $type,
        array $parents,
        RelationInterface $relation,
        CollectionCriteria $criteria,
        JsonApiRequestInterface $request,
        SerializerInterface $serializer,
    ): array {
        if (\count($relation->relatedTypes()) !== 1) {
            $candidates = [];
            foreach ($parents as $parent) {
                $value = $this->computed->read($parent, $relation, $request);
                $candidates[$serializer->getId($parent)] = \is_iterable($value) ? $value : [];
            }

            $polymorphicMembers = $this->polymorphicMembers ?? new ScopedPolymorphicMembers($this->providers);

            return \array_map(\count(...), $polymorphicMembers->narrow($server, $type, $relation, $candidates));
        }

        $batch = $this->providers->fetchRelatedBatch(
            $type,
            $parents,
            $relation,
            $criteria,
            $request,
            static fn(object $parent): string => $serializer->getId($parent),
        );

        $counts = [];
        foreach ($parents as $parent) {
            $wireId = $serializer->getId($parent);
            $result = $batch->for($wireId);
            $counts[$wireId] = \is_array($result->items) ? \count($result->items) : \iterator_count($result->items);
        }

        return $counts;
    }

    /**
     * Whether `$relation` counts the members its closure already returned for every one of
     * `$parents` this operation: a computed relation the include preload read, counted with no
     * filter. A filtered count goes to the provider, whose filter vocabulary it is.
     *
     * @param list<object> $parents
     */
    private function readComputed(array $parents, RelationInterface $relation, CollectionCriteria $criteria): bool
    {
        if (!ComputedRelationValues::computes($relation) || $criteria->queryParameters->filter !== [] || FilterDefaults::apply([], $criteria->filters) !== []) {
            return false;
        }

        foreach ($parents as $parent) {
            if (!$this->computed->has($parent, $relation)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Counts the members a computed `$relation`'s closure returned for each of `$parents`.
     *
     * @param list<object> $parents
     *
     * @return array<string, int>
     */
    private function countComputed(array $parents, RelationInterface $relation, JsonApiRequestInterface $request, SerializerInterface $serializer): array
    {
        $counts = [];
        foreach ($parents as $parent) {
            $value = $this->computed->read($parent, $relation, $request);
            $counts[$serializer->getId($parent)] = \is_iterable($value) ? \iterator_count($value) : 0;
        }

        return $counts;
    }

    /**
     * Counts a to-many its parent's provider doesn't count over what each parent model holds,
     * filtered as its related endpoint cuts it ({@see DataProviderRegistry::readsOffModel()}).
     *
     * @param list<object> $parents
     *
     * @return array<string, int>
     */
    private function countOffModel(string $type, array $parents, RelationInterface $relation, CollectionCriteria $criteria, JsonApiRequestInterface $request, SerializerInterface $serializer): array
    {
        $relatedType = $relation->relatedTypes()[0] ?? $type;
        $provider = $this->providers->forType($relatedType);

        $counts = [];
        foreach ($parents as $parent) {
            $items = $provider->fetchRelatedCollection($relatedType, $parent, $relation, $criteria, $request)->items;
            $counts[$serializer->getId($parent)] = \is_array($items) ? \count($items) : \iterator_count($items);
        }

        return $counts;
    }

    /**
     * The filters-only {@see CollectionCriteria} for one `?withCount`-named relation: the
     * relation's `relatedQuery[<rel>][filter]` resolved against the merged related-collection
     * filter vocabulary, with NO window (a count needs no page) and NO sort/default order
     * (order is irrelevant to a count — and a parent-rooted grouped count cannot ORDER BY a
     * related column). In the common no-relatedQuery case the request's filter is empty, so
     * the criteria is inert and the count is raw membership.
     */
    private function countCriteria(Server $server, string $type, RelationInterface $relation, JsonApiRequestInterface $request, bool $pivotColumns): CollectionCriteria
    {
        $relatedType = $relation->relatedTypes()[0] ?? null;
        $relatedResource = $relatedType !== null && Polymorphism::isMonomorphic($relation)
            ? $this->types->resourceFor($server, $relatedType)
            : null;

        $relatedQuery = $request->getRelatedQuery($relation->name());

        $criteria = $this->relationCriteria->criteriaFor(
            new QueryParameters(
                fields: [],
                includes: [],
                sort: [],
                filter: $relatedQuery->filter,
                pagination: $request->getPagination(),
            ),
            $relatedResource,
            $relation,
            null,
            includePivotFields: $pivotColumns,
            request: $request,
            server: $server,
            parentType: $type,
        );

        // Drop the related resource's default order — a count needs none, and on a
        // parent-rooted grouped count it would resolve a related column against the parent.
        return new CollectionCriteria(
            $criteria->queryParameters,
            $criteria->filters,
            $criteria->sorts,
            $criteria->window,
            defaultSort: [],
            aliasOf: $criteria->aliasOf,
            request: $criteria->request,
            paths: $criteria->paths,
        );
    }

    /**
     * The declared to-many countable relations of `$type` whose name appears in
     * `$requested` (the `?withCount` list). On a response mixing types core accepts a name
     * when any member type counts it, so a name `$type` doesn't count is skipped here.
     *
     * @param list<string> $requested
     *
     * @return list<RelationInterface>
     */
    private function countableRelations(Server $server, string $type, array $requested, JsonApiRequestInterface $request): array
    {
        $wanted = \array_flip($requested);

        $relations = [];
        foreach ($this->types->readableRelationsFor($server, $type, $request) as $relation) {
            if ($relation->isToMany()
                && $relation->isCountable()
                && isset($wanted[$relation->name()])) {
                $relations[] = $relation;
            }
        }

        return $relations;
    }
}
