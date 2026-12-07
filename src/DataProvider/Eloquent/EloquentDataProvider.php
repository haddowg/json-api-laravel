<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\DataProvider\Eloquent;

use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApi\Collection\CursorCollectionResult;
use haddowg\JsonApi\Collection\Keyset\CursorTokenMinter;
use haddowg\JsonApi\Collection\Keyset\KeysetColumn;
use haddowg\JsonApi\Collection\Keyset\KeysetResolver;
use haddowg\JsonApi\Collection\LinkRows\InMemoryLinkRows;
use haddowg\JsonApi\Collection\LinkRows\LinkRowKeysInterface;
use haddowg\JsonApi\Collection\LinkRows\LinkRowQuery;
use haddowg\JsonApi\Collection\LinkRows\LinkRowQueryInterface;
use haddowg\JsonApi\Collection\PartitionedCollectionResult;
use haddowg\JsonApi\Collection\WindowExecutor;
use haddowg\JsonApi\Exception\FilterValueInvalid;
use haddowg\JsonApi\Operation\QueryParameters;
use haddowg\JsonApi\Pagination\CursorCodec;
use haddowg\JsonApi\Pagination\CursorWindow;
use haddowg\JsonApi\Pagination\OffsetWindow;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsToMany as PivotRelation;
use haddowg\JsonApi\Resource\Field\DateTime;
use haddowg\JsonApi\Resource\Field\FieldInterface;
use haddowg\JsonApi\Resource\Field\ForeignKey;
use haddowg\JsonApi\Resource\Field\IdEncoderInterface;
use haddowg\JsonApi\Resource\Field\LinkRowFields;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\PivotRelationInterface;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Field\StoredIdForms;
use haddowg\JsonApi\Resource\Filter\FilterMatcher;
use haddowg\JsonApi\Resource\Filter\InMemory\ArrayFilterHandler;
use haddowg\JsonApi\Resource\Filter\WhereIdIn;
use haddowg\JsonApi\Resource\Filter\WhereIn;
use haddowg\JsonApi\Resource\Sort\InMemory\ArraySortHandler;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApi\Resource\Sort\SortDirective;
use haddowg\JsonApi\Resource\Sort\SortInterface;
use haddowg\JsonApi\Resource\Through\PivotRowRelations;
use haddowg\JsonApi\Resource\Through\RelationPath;
use haddowg\JsonApi\Schema\Relationship\IdentifiedMember;
use haddowg\JsonApiLaravel\DataProvider\AbstractDataProvider;
use haddowg\JsonApiLaravel\DataProvider\AdmitsIdsInterface;
use haddowg\JsonApiLaravel\DataProvider\CollectionCriteria;
use haddowg\JsonApiLaravel\DataProvider\CriteriaApplier;
use haddowg\JsonApiLaravel\DataProvider\DataProviderRegistry;
use haddowg\JsonApiLaravel\DataProvider\FetchesManyInterface;
use haddowg\JsonApiLaravel\DataProvider\FetchesPartitionsInterface;
use haddowg\JsonApiLaravel\DataProvider\FetchesTrashed;
use haddowg\JsonApiLaravel\DataProvider\ForeignKeyParents;
use haddowg\JsonApiLaravel\DataProvider\KeysCursorSortsInterface;
use haddowg\JsonApiLaravel\DataProvider\PartitionCriteria;
use haddowg\JsonApiLaravel\DataProvider\PartitionedFetch;
use haddowg\JsonApiLaravel\DataProvider\PivotAwareProviderInterface;
use haddowg\JsonApiLaravel\DataProvider\PivotCollectionResult;
use haddowg\JsonApiLaravel\DataProvider\PivotCursorCollectionResult;
use haddowg\JsonApiLaravel\DataProvider\QueriesFilteredCollectionInterface;
use haddowg\JsonApiLaravel\DataProvider\QueriesPivotColumnsInterface;
use haddowg\JsonApiLaravel\DataProvider\ReadsByForeignKeyInterface;
use haddowg\JsonApiLaravel\DataProvider\RelatedBatch;
use haddowg\JsonApiLaravel\DataProvider\RelationCriteriaFactory;
use haddowg\JsonApiLaravel\DataProvider\ScopedArrayFilterHandler;
use haddowg\JsonApiLaravel\DataProvider\ScopedArraySortHandler;
use haddowg\JsonApiLaravel\Server\IdEncoderResolver;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany as EloquentBelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany as EloquentMorphToMany;
use Illuminate\Database\Eloquent\Relations\Relation as EloquentRelation;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Str;

/**
 * The reference Eloquent read provider: the storage twin of the
 * in-memory witness, executing the SAME {@see CriteriaApplier} matching against a
 * real {@see Builder} so a spec test failing on one provider but not the other
 * localizes the bug to that provider's *execution*.
 *
 * One instance serves every Eloquent-mapped type — constructed with a
 * `type → model class-string` map (the analogue of the Doctrine provider's
 * `entityClassByType`) — so `TEntity` cannot narrow past `object`. It registers at
 * the lowest priority (`-128`) so an application provider at the default priority
 * shadows it for the types it serves.
 *
 * A collection fetch is one `Builder` pipeline: the shared {@see CriteriaApplier}
 * matches the requested `filter[…]`/`sort` parameters against the declared
 * vocabularies and pushes each down through the {@see EloquentFilterHandler} /
 * {@see EloquentSortHandler}; the window/count/count-free tail then runs through
 * the shared {@see WindowExecutor} over `offset`/`limit`/`count` closures — items
 * are never over-fetched (a countable page counts then fetches; a count-free page
 * probes `limit + 1`). A cursor (keyset) window is its own pushed-down execution
 * ({@see EloquentKeyset}: the forced NULL=largest `ORDER BY` + the keyset `WHERE`),
 * resolving its columns from the ONE {@see KeysetResolver} the in-memory witness
 * uses, so SQL vs PHP windowing cannot drift.
 *
 * **Relationship reads.** The six relation seams push the SAME core matching
 * down to Eloquent's relation machinery:
 *  - {@see fetchRelatedCollectionBatch()} — the `?include` fast path: Eloquent's own eager
 *    pipeline ({@see EloquentRelation::addEagerConstraints()} + `getEager()` + `match()`)
 *    over the whole page of parents in ONE query, then a wire-keyed read-back. The SAME
 *    path serves the monomorphic to-one arm (a `BelongsTo`'s built-in FK projection). A
 *    **windowed** batch is the Relationship Queries profile's SQL push-down —
 *    reaching this seam with a window throws (no PHP-window fallback,
 *    ever);
 *  - {@see countRelated()} — `?withCount`: one grouped `withCount()` correlated-subquery
 *    count for the whole page, zero-filled for the empty parents;
 *  - {@see fetchRelatedCollection()} — the related endpoint: a parent-scoped relation query
 *    (monomorphic) filtered/sorted/windowed through the shared pipeline, or the over-parity
 *    PHP window for a heterogeneous polymorphic to-many;
 *  - {@see relatedToOneMatches()}/{@see relatedToOneMatchesBatch()} — the filtered to-one
 *    probe: a `WHERE id (IN) … AND <filters>` existence check;
 *  - {@see fetchRelationshipPivot()} — `belongsToMany` pivot READ off the loaded pivot
 *    accessor.
 *
 * The `setRelation` write-back the include batcher applies makes
 * {@see Model::relationLoaded()} true, which the {@see EloquentRelationshipLoadState}
 * reports so a preloaded lazy relation renders without a re-fetch (the load-state seam).
 *
 * **Wiring.** The `type → model` map is either constructed by hand and registered at
 * `-128` (see the workbench provider), or — the zero-config path — resolved from the discovered resources (the
 * `#[AsJsonApiResource(model:)]` declarations plus the convention guess under
 * `jsonapi.eloquent.model_namespace`, via the
 * {@see \haddowg\JsonApiLaravel\Eloquent\ModelMapResolver}) and auto-registered at
 * `-256`, the Laravel twin of the bundle's `DoctrineEntityMapPass`. Hand wiring always
 * sits above the auto pair, so it shadows per type.
 *
 * @extends AbstractDataProvider<object>
 * @implements PivotAwareProviderInterface<object>
 */
final class EloquentDataProvider extends AbstractDataProvider implements FetchesTrashed, QueriesPivotColumnsInterface, FetchesManyInterface, AdmitsIdsInterface, QueriesFilteredCollectionInterface, LinkRowQueryInterface, LinkRowKeysInterface, ReadsByForeignKeyInterface, KeysCursorSortsInterface, PivotRowRelations, PivotAwareProviderInterface, FetchesPartitionsInterface
{
    private readonly CriteriaApplier $applier;

    private readonly WindowExecutor $windowExecutor;

    private readonly EloquentFilterHandler $filterHandler;

    private readonly EloquentSortHandler $sortHandler;

    /**
     * The core reference in-memory handlers, used ONLY for the over-parity polymorphic
     * to-many related endpoint (a heterogeneous morph set has no single scoped SQL query,
     * so it is read off the parent and filtered/sorted/windowed in PHP — the SAME
     * execution the in-memory witness runs, so the two stay byte-identical). Every
     * monomorphic path pushes down to SQL through the Eloquent handlers instead.
     */
    private readonly ScopedArrayFilterHandler $arrayFilterHandler;

    private readonly ScopedArraySortHandler $arraySortHandler;

    private readonly KeysetResolver $keysetResolver;

    private readonly CursorTokenMinter $minter;

    /**
     * @var array<string, class-string<Model>>
     */
    private readonly array $modelByType;

    /**
     * The id-encoder resolver wire ids decode through — injected, or
     * resolved lazily from the container on first use so the hand-constructed
     * reference wiring (`new EloquentDataProvider($modelByType)`) keeps working.
     */
    private ?IdEncoderResolver $idEncoders;

    private readonly EloquentPivotRowRelations $pivotRows;

    private bool $idEncodersResolved;

    /**
     * @param array<string, class-string<Model>>          $modelByType a `type → Eloquent model FQCN` map
     * @param iterable<EloquentFilterArmInterface<Model>> $filterArms  author arms for custom `FilterInterface` types
     * @param iterable<EloquentSortArmInterface<Model>>   $sortArms    author arms for custom `SortInterface` types
     * @param IdEncoderResolver|null                      $idEncoders  resolves a type's id encoder (wire-id decode); null resolves it lazily from the container
     */
    public function __construct(array $modelByType, iterable $filterArms = [], iterable $sortArms = [], ?IdEncoderResolver $idEncoders = null)
    {
        $this->modelByType = $modelByType;
        $this->idEncoders = $idEncoders;
        $this->idEncodersResolved = $idEncoders !== null;
        $this->applier = new CriteriaApplier();
        $this->windowExecutor = new WindowExecutor();
        $this->filterHandler = new EloquentFilterHandler($filterArms, new ModelEncoders($modelByType, fn(string $type): ?IdEncoderInterface => $this->encoderFor($type)), $this->resourceFor(...));
        $this->sortHandler = new EloquentSortHandler($sortArms);
        $this->arrayFilterHandler = new ScopedArrayFilterHandler(new ArrayFilterHandler());
        $this->arraySortHandler = new ScopedArraySortHandler(new ArraySortHandler());
        $this->keysetResolver = new KeysetResolver();
        $this->minter = new CursorTokenMinter(new CursorCodec());
        $this->pivotRows = new EloquentPivotRowRelations($modelByType);
    }

    /**
     * The relation the pivot rows of `$relation` hold under `$member`: a relation method of
     * the pivot model it joins through, reaching the type this provider serves with the model
     * that relation targets.
     */
    public function pivotRowRelation(PivotRelationInterface $relation, string $parentType, string $member): ?RelationInterface
    {
        return $this->pivotRows->pivotRowRelation($relation, $parentType, $member);
    }

    public function supports(string $type): bool
    {
        return isset($this->modelByType[$type]);
    }

    /**
     * The Eloquent model FQCN backing `$type`, or `null` when this provider does not
     * serve it. Exposed so the deploy-time servability warmer can introspect the model
     * (its relation methods, morph map) for an Eloquent-backed type without re-deriving
     * the `type → model` map.
     *
     * @return class-string<Model>|null
     */
    public function modelClassFor(string $type): ?string
    {
        return $this->modelByType[$type] ?? null;
    }

    public function fetchOne(string $type, string $id): ?object
    {
        // Decode the wire id to its storage key when the type declares an encoder.
        // An undecodable id is a 404: no row holds that key, so short-circuit without
        // querying (the SPI stays wire-id — only this reference impl decodes; ADR 0008).
        $keys = $this->storageKeyForms($type, $id);
        if ($keys === []) {
            return null;
        }

        return $this->newQuery($type)->whereKey(\count($keys) === 1 ? $keys[0] : $keys)->first();
    }

    /**
     * The rows of `$type` among `$ids`, decoded and read in one query.
     *
     * @param list<string> $ids
     *
     * @return list<object>
     */
    public function fetchMany(string $type, array $ids): array
    {
        $keys = [];
        foreach ($ids as $id) {
            \array_push($keys, ...$this->storageKeyForms($type, $id));
        }

        return $keys === [] ? [] : \array_values($this->newQuery($type)->whereKey($keys)->get()->all());
    }

    /**
     * One key-only query under the model's global scopes.
     */
    public function admitIds(string $type, array $ids): array
    {
        $byKey = [];
        $keys = [];
        foreach ($ids as $id) {
            foreach ($this->storageKeyForms($type, $id) as $key) {
                if (\is_int($key) || \is_string($key)) {
                    $byKey[StoredIdForms::comparable($key)][$id] = $id;
                    $keys[] = (string) $key;
                }
            }
        }

        if ($byKey === []) {
            return [];
        }

        $query = $this->newQuery($type);
        $model = $query->getModel();
        $admitted = [];
        // The stored keys, read past the key's cast, compare with the decoded ids, a
        // uuid-like key in either case.
        foreach ($query->whereKey(\array_values(\array_unique($keys)))->toBase()->pluck($model->qualifyColumn($model->getKeyName())) as $key) {
            $compared = StoredKey::comparable($key);
            if ($compared !== null) {
                \array_push($admitted, ...\array_values($byKey[StoredIdForms::comparable($compared)] ?? []));
            }
        }

        return $admitted;
    }

    /**
     * The single resource of `$type` with `$id` **including** soft-deleted rows — the
     * trashed-inclusive twin of {@see fetchOne()} the {@see FetchesTrashed} capability exposes,
     * consulted only for a `resolvesTrashed` action (the synthesized restore/force-delete).
     * A type whose model is not soft-deletable simply resolves as usual (the `withTrashed()`
     * guard is inert).
     */
    public function fetchOneWithTrashed(string $type, string $id): ?object
    {
        $keys = $this->storageKeyForms($type, $id);
        if ($keys === []) {
            return null;
        }

        return $this->newQueryWithTrashed($type)->whereKey(\count($keys) === 1 ? $keys[0] : $keys)->first();
    }

    /**
     * @return CollectionResult<object>
     */
    public function fetchCollection(string $type, CollectionCriteria $criteria): CollectionResult
    {
        $builder = $this->newQuery($type);

        // A cursor (keyset) window is its own pushed-down execution (the keyset
        // WHERE + the forced NULL=largest ORDER BY); the OffsetWindow / null-window
        // path stays byte-identical below. The keyset still applies the FILTERS via
        // the shared applier (and validates `?sort` through the resolver) but builds
        // its OWN order, never the plain sort handler.
        if ($criteria->window instanceof CursorWindow) {
            return $this->runCursor($builder, $criteria, $criteria->window);
        }

        $builder = $this->applier->apply($criteria, $builder, $this->filterHandler, $this->sortHandler);

        // Count-free by default: the executor counts the pre-window total and
        // fetches the windowed page only when the handler resolved a COUNT for this
        // fetch (the paginator's withCount() author opt-in, or ?withCount=_self_
        // under a countable() resource); otherwise it fetches count-free via the
        // window+1 probe (no COUNT) and reports `hasMore`.
        return $this->windowExecutor->run(
            $criteria->window,
            countable: $criteria->wantsCount,
            all: static fn(): array => \array_values($builder->get()->all()),
            count: static fn(): int => (clone $builder)->reorder()->count(),
            page: static fn(int $offset, int $limit): array => \array_values(
                (clone $builder)->offset($offset)->limit($limit)->get()->all(),
            ),
            probe: static fn(int $offset, int $limit): array => \array_values(
                (clone $builder)->offset($offset)->limit($limit)->get()->all(),
            ),
        );
    }

    /**
     * Every partition in one `ROW_NUMBER() OVER (PARTITION BY ...)` query, through Eloquent's
     * `groupLimit()`, when the partition filter compares a column the query can read on each
     * row: a column of the model (`WhereIn`), the foreign key of a `BelongsTo` the id filter
     * reaches through, or the related key of a `BelongsToMany`'s join table, joined and
     * restricted to the requested ids the related model's global scopes admit. The filtered
     * query is ordered by the request's sort, then the key, and a counted page reads each
     * partition's total off `COUNT(*) OVER`. A first cursor page orders the window by its
     * keyset and mints each partition's cursors from its rows.
     *
     * Any other partition filter, a counted or bounded cursor page, or a stored key that maps
     * back to no requested value reads one collection per value instead.
     */
    public function fetchPartitioned(string $type, PartitionCriteria $criteria): PartitionedCollectionResult
    {
        return $this->windowPartitions($type, $criteria) ?? PartitionedFetch::perValue($this, $type, $criteria);
    }

    /**
     * The windowed arm of {@see fetchPartitioned()}, or null when it can't serve the page.
     *
     * @return PartitionedCollectionResult<object>|null
     */
    private function windowPartitions(string $type, PartitionCriteria $criteria): ?PartitionedCollectionResult
    {
        $window = $criteria->window;
        $collection = $criteria->criteria;
        $cursor = $window instanceof CursorWindow && $window->after === null && $window->before === null && !$collection->wantsCount;
        if (!$window instanceof OffsetWindow && !$cursor) {
            return null;
        }

        $builder = $this->newQuery($type);
        $model = $builder->getModel();
        $builder->select($model->qualifyColumn('*'));

        $partition = $this->partitionColumn($builder, $criteria);
        if ($partition === null) {
            return null;
        }

        $grammar = $builder->getQuery()->getGrammar();
        $builder->addSelect(new Expression($grammar->wrap($partition->column) . ' as ' . $grammar->wrap(PartitionColumn::KEY_ALIAS)));
        $countable = $window instanceof OffsetWindow && $collection->wantsCount;
        $columns = [];
        $keyset = null;

        if ($window instanceof OffsetWindow) {
            $this->applier->apply($collection, $builder, $this->filterHandler, $this->sortHandler);
            $builder->orderBy($model->qualifyColumn($model->getKeyName()), 'asc');
            if ($countable) {
                $builder->addSelect(new Expression('count(*) over (partition by ' . $grammar->wrap($partition->column) . ') as ' . $grammar->wrap(PartitionColumn::TOTAL_ALIAS)));
                // Every row up to the window is read, so a partition the window passes still
                // carries its total.
                $builder->getQuery()->groupLimit($window->offset + $window->limit, $partition->column);
            } else {
                if ($window->offset > 0) {
                    $builder->offset($window->offset);
                }
                $builder->getQuery()->groupLimit($window->limit + 1, $partition->column);
            }
        } else {
            [$columns, $paths] = $this->applier->keysetColumns($collection, $this->keysetResolver->resolve(
                $collection->queryParameters->sort,
                $collection->sorts,
                $collection->defaultSort,
                $model->getKeyName(),
                request: $collection->request,
            ));
            $this->applier->apply($this->filtersOnly($collection), $builder, $this->filterHandler, $this->sortHandler);
            $keyset = new EloquentKeyset($model, $paths !== null ? $this->sortHandler->forPaths($paths) : $this->sortHandler);
            $keyset->orderBy($builder, $columns);
            $builder->getQuery()->groupLimit($window->limit + 1, $partition->column);
        }

        $byValue = \array_fill_keys($criteria->values, []);
        $totals = [];
        foreach ($builder->get()->all() as $row) {
            $values = $partition->valuesOf($row->getAttribute(PartitionColumn::KEY_ALIAS));
            if ($values === null) {
                return null;
            }
            $total = $row->getAttribute(PartitionColumn::TOTAL_ALIAS);
            foreach ([PartitionColumn::KEY_ALIAS, PartitionColumn::TOTAL_ALIAS, 'laravel_row'] as $alias) {
                $row->offsetUnset($alias);
            }
            foreach ($values as $value) {
                $byValue[$value][] = $row;
                $totals[$value] = \is_numeric($total) ? (int) $total : 0;
            }
        }

        $partitions = [];
        foreach ($byValue as $value => $rows) {
            $value = (string) $value;
            if ($window instanceof CursorWindow) {
                \assert($keyset !== null);
                $hasMore = \count($rows) > $window->limit;
                $partitions[$value] = $this->mintSelected(
                    $keyset,
                    $columns,
                    \array_values(\array_slice($rows, 0, $window->limit)),
                    fn(array $columns, array $page, callable $readValue): CursorCollectionResult => $this->minter->mint($window, $columns, $page, $hasMore, $readValue),
                    static fn(object $row, string $column): string|int|float|bool|null => CursorTokenMinter::coerce(self::keysetValue($row, $column, null)),
                );

                continue;
            }

            if ($countable) {
                $partitions[$value] = new CollectionResult(\array_slice($rows, $window->offset, $window->limit), $totals[$value] ?? 0, windowed: true);

                continue;
            }

            $hasMore = \count($rows) > $window->limit;
            $partitions[$value] = new CollectionResult(\array_slice($rows, 0, $window->limit), null, windowed: true, hasMore: $hasMore);
        }

        return new PartitionedCollectionResult($partitions);
    }

    /**
     * The column the partition filter of `$criteria` compares, when the window can read it on
     * each row, with the join that reaches it bound on `$builder`; null otherwise.
     *
     * @param Builder<Model> $builder
     */
    private function partitionColumn(Builder $builder, PartitionCriteria $criteria): ?PartitionColumn
    {
        $collection = $criteria->criteria;
        $filter = FilterMatcher::match($collection->filters, $criteria->key, $collection->request);
        if ($filter === null) {
            return null;
        }
        $paths = $collection->paths;
        $filter = $paths?->resolve($filter) ?? $filter;

        $path = $filter instanceof WhereIn || $filter instanceof WhereIdIn ? $filter->resolvedThrough() : null;
        if ($path !== null) {
            if (!$filter instanceof WhereIdIn || \count($path->hops) !== 1 || $path->reachesPivot()) {
                return null;
            }

            return $this->relatedPartitionColumn($builder, $criteria, $path->hops[0]->relation, $path);
        }

        if (!$filter instanceof WhereIn || $filter->through !== null || $filter->deserialize !== null || \str_contains($filter->column, '.')) {
            return null;
        }

        $valuesByKey = [];
        foreach ($criteria->values as $value) {
            $valuesByKey[PartitionColumn::comparable($value) ?? $value][] = $value;
        }

        return new PartitionColumn($builder->getModel()->qualifyColumn($filter->column), $valuesByKey);
    }

    /**
     * The partition column of an id filter one relation hop away: the foreign key of a
     * `BelongsTo`, which holds one partition per row, or the related key of a
     * `BelongsToMany`'s join table, joined and restricted to the requested ids the related
     * model's global scopes admit, so a row joins once per partition it sits in.
     *
     * @param Builder<Model> $builder
     */
    private function relatedPartitionColumn(Builder $builder, PartitionCriteria $criteria, RelationInterface $relation, RelationPath $path): ?PartitionColumn
    {
        $relatedTypes = $relation->relatedTypes();
        if (\count($relatedTypes) !== 1
            || $criteria->criteria->paths?->refuses($relation) === true
            || ForeignKey::nameOf($relation) !== null
            || !isset($this->modelByType[$relatedTypes[0]])) {
            return null;
        }

        $model = $builder->getModel();
        $method = $relation->column() ?? $relation->name();
        if (!\method_exists($model, $method)) {
            return null;
        }
        $eloquent = EloquentRelation::noConstraints(static fn(): mixed => $model->{$method}());
        if (!$eloquent instanceof EloquentRelation || $eloquent->getQuery()->getQuery()->wheres !== []) {
            return null;
        }
        $related = $eloquent->getRelated();

        $valuesByKey = [];
        $stored = [];
        foreach ($criteria->values as $value) {
            try {
                $key = $path->storageValue($criteria->key, $value);
            } catch (FilterValueInvalid) {
                continue;
            }
            $key = $path->leafId()?->encoder() === null && \is_string($key) ? $this->storageKey($relatedTypes[0], $key) : $key;
            $comparable = PartitionColumn::comparable($key);
            if ($comparable === null) {
                continue;
            }
            $valuesByKey[$comparable][] = $value;
            $stored[] = $key;
        }
        if ($stored === []) {
            return null;
        }

        if ($eloquent instanceof BelongsTo) {
            return $eloquent->getOwnerKeyName() === $related->getKeyName()
                ? new PartitionColumn($eloquent->getQualifiedForeignKeyName(), $valuesByKey)
                : null;
        }

        if (!$eloquent instanceof EloquentBelongsToMany || $eloquent instanceof EloquentMorphToMany || $eloquent->getRelatedKeyName() !== $related->getKeyName()) {
            return null;
        }

        $forms = StoredIdForms::forms(null, $stored);
        $relatedKey = PartitionColumn::JOIN_ALIAS . '.' . $eloquent->getRelatedPivotKeyName();
        /** @var Builder<Model> $admitted */
        $admitted = $related->newQuery();
        $admitted->select($related->getQualifiedKeyName())->whereIn($related->getQualifiedKeyName(), $forms);

        $builder
            ->join($eloquent->getTable() . ' as ' . PartitionColumn::JOIN_ALIAS, PartitionColumn::JOIN_ALIAS . '.' . $eloquent->getForeignPivotKeyName(), '=', $model->qualifyColumn($eloquent->getParentKeyName()))
            ->whereIn($relatedKey, $forms)
            ->whereIn($relatedKey, $admitted->toBase());

        return new PartitionColumn($relatedKey, $valuesByKey);
    }

    /**
     * @return Builder<Model>
     */
    public function queryFiltered(string $type, CollectionCriteria $criteria): Builder
    {
        return $this->applier->applyFilters($criteria, $this->newQuery($type), $this->filterHandler);
    }

    /**
     * @param positive-int $batch
     *
     * @return \Generator<int, Model, mixed, void>
     */
    public function eachFiltered(string $type, CollectionCriteria $criteria, int $batch): \Generator
    {
        $builder = $this->queryFiltered($type, $criteria);
        $model = $builder->getModel();

        // Qualified, so a filter that joins another table cannot make the key ambiguous.
        foreach ($builder->lazyById($batch, $model->getQualifiedKeyName(), $model->getKeyName()) as $row) {
            yield $row;
        }
    }

    /**
     * The related-collection endpoint (`GET /{type}/{id}/{rel}`) for a to-many relation:
     *  - **monomorphic**: the relation's own Eloquent query — already scoped to the parent
     *    (`$parent->{$method}()` adds the FK/pivot constraint) — filtered/sorted through the
     *    shared {@see CriteriaApplier} and windowed through the shared {@see WindowExecutor}
     *    over `offset`/`limit`/`count` closures, byte-identical to the primary collection tail;
     *  - **polymorphic** (a heterogeneous morph set, no single scoped SQL query): the
     *    over-parity path — read the mixed set off the parent via the relation accessor and
     *    filter/sort/window it in PHP through core's reference in-memory handlers, the SAME
     *    execution the in-memory witness runs (so an unknown `filter`/`sort` still `400`s and
     *    the two providers stay byte-identical). Doctrine throws here; this supports it.
     *
     * A **cursor** (keyset) window declared on the relation (`->paginate(CursorPaginator …)`)
     * runs the SAME {@see runCursor()} push-down the primary collection runs — the relation
     * query is already scoped to the parent, so the keyset (the forced NULL=largest ORDER BY
     * + the strictly-after WHERE) simply composes on top of the FK/pivot constraint. That
     * includes a pivot-carrying `belongsToMany`: the keyset columns qualify off the RELATED
     * table (never the join's pivot columns), so the cursor page slots under the handler's
     * `meta.pivot` wrap unchanged. Shared with the in-memory witness and the
     * bundle's Doctrine provider, so the parent-scoped keyset page stays refereed
     * byte-for-byte. The polymorphic PHP-window path does not window a
     * cursor (no single related keyset vocabulary).
     *
     * @return CollectionResult<object>
     */
    public function fetchRelatedCollection(
        string $relatedType,
        object $parent,
        RelationInterface $relation,
        CollectionCriteria $criteria,
        JsonApiRequestInterface $request,
    ): CollectionResult {
        $relationQuery = \count($relation->relatedTypes()) === 1 && $parent instanceof Model
            ? $this->relationQuery($parent, $relation)
            : null;

        // A heterogeneous polymorphic to-many (or a non-Eloquent/extracted monomorphic
        // relation) has no single scoped SQL query — read the mixed set off the parent and
        // window it in PHP, exactly as the in-memory witness does.
        if ($relationQuery === null) {
            return $this->windowInPhp($criteria, $parent, $relation, $request);
        }

        // Constrain the SELECT to the related table's own columns BEFORE applying criteria.
        // A joined relation (BelongsToMany / monomorphic MorphToMany / a `through`) carries
        // the pivot INNER JOIN on its base query but NOT the relation's own `related.*`
        // projection (Eloquent's BelongsToMany::get() adds that via shouldSelect()). A raw
        // `select *` across the join hydrates every pivot column onto the related model, and
        // a pivot column whose name collides with the related table's — a pivot `id` (the
        // standard `$table->id()`), or `withTimestamps()` on created_at/updated_at — silently
        // overwrites the model attribute (PDO assoc keeps the LAST duplicate), so the related
        // resource would render the PIVOT ROW's id as its JSON:API id. Qualifying to
        // `related.*` is exactly what Eloquent's own relation get() does; for a non-joined
        // relation (HasMany/BelongsTo) it is a harmless `table.*`.
        $builder = $relationQuery->getQuery()->select($relationQuery->getRelated()->qualifyColumn('*'));
        $this->replaceMethodOrder($builder, $relation, $criteria);

        // A pivot relation resolves `pivot.` filter/sort columns against its join table and
        // selects the pivot row with each member, so `meta.pivot` reads off the same page.
        $filterHandler = $this->filterHandler;
        $sortHandler = $this->sortHandler;
        $pivot = null;
        if ($relationQuery instanceof EloquentBelongsToMany && $this->queriesPivotColumns($parent, $relation)) {
            $filterHandler = $filterHandler->forPivot($relationQuery);
            $sortHandler = $sortHandler->forPivot($relationQuery);
            $this->selectPivot($builder, $relationQuery);
            $pivot = $relationQuery;
        }

        // A cursor (keyset) window is its own pushed-down execution, exactly as on the
        // primary collection: the builder is already parent-scoped, so the keyset WHERE
        // + the forced NULL=largest ORDER BY compose on top of the relation constraint.
        if ($criteria->window instanceof CursorWindow) {
            return $this->runCursor($builder, $criteria, $criteria->window, $filterHandler, $sortHandler, $pivot);
        }

        $builder = $this->applier->apply($criteria, $builder, $filterHandler, $sortHandler);

        // Count-free by default: count the pre-window total only when the handler
        // resolved a COUNT (the relation paginator's withCount(), or ?withCount=_self_ under
        // a countable() relation); otherwise probe window+1 and report `hasMore`.
        return $this->windowExecutor->run(
            $criteria->window,
            countable: $criteria->wantsCount,
            all: static fn(): array => \array_values($builder->get()->all()),
            count: static fn(): int => (clone $builder)->reorder()->count(),
            page: static fn(int $offset, int $limit): array => \array_values(
                (clone $builder)->offset($offset)->limit($limit)->get()->all(),
            ),
            probe: static fn(int $offset, int $limit): array => \array_values(
                (clone $builder)->offset($offset)->limit($limit)->get()->all(),
            ),
        );
    }

    /**
     * The batched related fetch — the `?include` fast path (the literal
     * "addEagerConstraints + getEager + dictionary matching"). It runs Eloquent's own eager
     * pipeline over the whole page of parents in ONE query per relation (no top-level
     * `with()` orchestrator), then reads each parent's matched relation back into a
     * wire-keyed {@see RelatedBatch}. The SAME path serves the monomorphic to-one arm:
     * Eloquent unifies eager loading across cardinalities, so a `BelongsTo`'s built-in FK
     * projection (`whereIn(ownerKey, keys)`) is just a different {@see EloquentRelation}
     * through the identical code.
     *
     * `match()` both partitions (the dictionary match) AND {@see Model::setRelation()}s each
     * parent, so the write that makes {@see Model::relationLoaded()} true (and the
     * load-state seam report loaded) happens here; the orchestrator's own `setRelation()`
     * is then idempotent.
     *
     * **No PHP-window fallback (ADR 0004).** A windowed multi-parent batch
     * is the Relationship Queries profile's SQL push-down ({@see fetchWindowedBatch()}): one
     * `groupLimit`/`ROW_NUMBER() OVER (PARTITION BY <parent FK> ORDER BY <relation order>, <pk>)`
     * query bounds each parent's partition to page 1, deterministic on ties through the
     * appended primary-key tiebreak that the in-memory witness's `withPkTiebreak` mirrors. A
     * real relation that cannot push down (a polymorphic relation the batcher never windows)
     * throws rather than windowing in PHP; a computed/`extractUsing` relation with no Eloquent
     * method is windowed in PHP over the members it computes.
     *
     * A relation this provider cannot batch (a computed/`extractUsing` column with no
     * Eloquent relation method, a polymorphic relation the include orchestrator already
     * skips, or a page carrying no Eloquent models) returns an empty {@see RelatedBatch}, so
     * the relation renders lazily.
     */
    public function fetchRelatedCollectionBatch(
        string $parentType,
        array $parents,
        RelationInterface $relation,
        CollectionCriteria $criteria,
        JsonApiRequestInterface $request,
    ): RelatedBatch {
        $batch = $this->loadRelatedCollectionBatch($parentType, $parents, $relation, $criteria, $request);

        return $this->withPivotMaps($parentType, $parents, $relation, $batch);
    }

    /**
     * `$batch` with each parent's page of a pivot relation carrying its members' pivot
     * values, which the members' pivot rows hold as the batch loaded them.
     *
     * @param list<object> $parents
     */
    private function withPivotMaps(string $parentType, array $parents, RelationInterface $relation, RelatedBatch $batch): RelatedBatch
    {
        $models = $this->eloquentModels($parents);
        if ($models === [] || !$relation->isToMany() || $this->pivotRelation($models[0], $relation) === null) {
            return $batch;
        }

        $encoder = $this->encoderFor($parentType);
        $results = [];
        foreach ($models as $model) {
            $wireId = $this->wireId($model, $encoder);
            if ($batch->has($wireId)) {
                $results[$wireId] = $this->withPivotMap($model, $relation, $batch->for($wireId));
            }
        }

        return new RelatedBatch($results);
    }

    /**
     * `$result` as the pivot result its members' loaded pivot rows make it, or as it is when
     * `$relation` is not a pivot relation of `$parent`.
     *
     * @param CollectionResult<object> $result
     *
     * @return CollectionResult<object>
     */
    private function withPivotMap(object $parent, RelationInterface $relation, CollectionResult $result): CollectionResult
    {
        if ($result instanceof PivotCollectionResult || $result instanceof PivotCursorCollectionResult) {
            return $result;
        }

        $items = \is_array($result->items) ? \array_values($result->items) : \iterator_to_array($result->items, false);
        $eloquentRelation = $this->pivotRelation($parent, $relation);
        $pivotMap = $eloquentRelation !== null && $relation instanceof PivotRelation
            ? $this->readPivots($eloquentRelation, $relation, \array_values(\array_filter($items, \is_object(...))))
            : [];

        return $result instanceof CursorCollectionResult
            ? new PivotCursorCollectionResult($items, $pivotMap, $result->cursorBefore, $result->cursorAfter, $result->hasPrevious, $result->hasMore, $result->total)
            : new PivotCollectionResult($items, $pivotMap, $result->total, $result->windowed, $result->hasMore);
    }

    /**
     * @param list<object> $parents
     */
    private function loadRelatedCollectionBatch(
        string $parentType,
        array $parents,
        RelationInterface $relation,
        CollectionCriteria $criteria,
        JsonApiRequestInterface $request,
    ): RelatedBatch {
        if ($criteria->window !== null) {
            return $this->fetchWindowedBatch($parentType, $parents, $relation, $criteria, $request);
        }

        $models = $this->eloquentModels($parents);
        if ($models === []) {
            return new RelatedBatch([]);
        }

        $eager = $this->eagerRelation($models[0], $relation);
        if ($eager === null) {
            return new RelatedBatch([]);
        }

        $method = $this->relationMethod($relation);

        // A to-many reads in its order: the relation's own default, else the related type's,
        // pushed onto the eager query exactly as the related endpoint orders its page.
        if ($relation->isToMany()) {
            $this->replaceMethodOrder($eager->getQuery(), $relation, $criteria);
            [$filterHandler, $sortHandler] = $this->handlersFor($eager, $models[0], $relation);
            $this->applier->apply($criteria, $eager->getQuery(), $filterHandler, $sortHandler);
        }

        // Eloquent's own eager pipeline: one query for the whole page, then the ORM-correct
        // dictionary partition + setRelation per parent (Builder::eagerLoadRelation's shape).
        $models = EagerMatch::run($eager, $models, $method);

        $encoder = $this->encoderFor($parentType);

        $results = [];
        foreach ($models as $model) {
            $related = $model->getRelation($method);

            if ($relation->isToMany()) {
                $items = $related instanceof EloquentCollection ? \array_values($related->all()) : [];
            } else {
                $items = $related instanceof Model ? [$related] : [];
            }

            $results[$this->wireId($model, $encoder)] = new CollectionResult($items);
        }

        return new RelatedBatch($results);
    }

    /**
     * The windowed multi-parent relation batch — the Relationship Queries profile's SQL
     * push-down. It bounds each parent's related partition to page
     * 1 of the relation's order in ONE query via Eloquent's own group-limit
     * (`ROW_NUMBER() OVER (PARTITION BY <parent FK> ORDER BY <sort>, <pk>)`), then partitions
     * the bounded rows per parent through the eager pipeline's dictionary `match()`. The order
     * is the requested/default sort followed by the primary key ASC — the SAME final tiebreak
     * the in-memory witness's `withPkTiebreak` appends, so the two providers resolve a tie to
     * byte-identical pages (the determinism referee). NULL ordering is the shared
     * applier's plain `ORDER BY`, which on SQLite (and MySQL) places NULLs first on ASC / last
     * on DESC — byte-identical to the witness's `<=>` comparator.
     *
     * The window is applied through the relation's own `limit()`: a multi-parent eager relation
     * has a non-existing parent, so `HasOneOrMany::limit()` / `BelongsToMany::limit()` route to
     * `Builder::groupLimit($value, $existenceCompareKey)` — the qualified foreign key (or, for
     * a `belongsToMany`, the qualified foreign pivot key) becomes the `PARTITION BY` column. A
     * countable relation bounds to `limit` rows and takes the per-parent total from the SAME
     * grouped `COUNT` {@see countRelated()} builds (zero-filled); a count-free relation bounds
     * to `limit + 1` and reads the surplus row as the `hasMore` probe. The group-limit derived
     * table re-exposes every inner column via its outer `SELECT *`, so both `match()` (reading
     * the FK) and the `belongsToMany` pivot hydration survive the wrap.
     *
     * There is NO PHP-window fallback for a real relation: a polymorphic
     * relation (which the batcher never windows) cannot push down and throws. A computed
     * relation with no Eloquent method has no query at all, so it is windowed in PHP over the
     * members it computes, like its related endpoint.
     *
     * @param list<object> $parents
     *
     * @return RelatedBatch
     */
    private function fetchWindowedBatch(
        string $parentType,
        array $parents,
        RelationInterface $relation,
        CollectionCriteria $criteria,
        JsonApiRequestInterface $request,
    ): RelatedBatch {
        $window = $criteria->window;

        // A computed relation (no Eloquent relation method, such as an `extractUsing()` view) has
        // no query to push down. Its members are already in PHP, so each parent's page is
        // windowed there, exactly as its related endpoint windows it. A real relation
        // never falls back to PHP.
        $models = $this->eloquentModels($parents);
        if ($models !== [] && \count($relation->relatedTypes()) === 1 && $this->eagerRelation($models[0], $relation) === null) {
            $encoder = $this->encoderFor($parentType);
            $results = [];
            foreach ($models as $model) {
                $results[$this->wireId($model, $encoder)] = $this->windowInPhp($criteria, $model, $relation, $request);
            }

            return new RelatedBatch($results);
        }

        // A CURSOR (keyset) windowed include: an include carries no cursor token (the
        // Relationship Queries profile pins the included page to page 1), so the window
        // is boundaryless — a FIRST cursor page per parent. It collapses to ONE
        // group-limit query exactly like the offset branch above, only ordered by the
        // resolved keyset columns instead of the sort + hardcoded id ASC.
        if ($window instanceof CursorWindow) {
            return $this->fetchWindowedCursorBatch($parentType, $parents, $relation, $criteria, $request, $window);
        }

        if (!$window instanceof OffsetWindow) {
            throw new \LogicException(\sprintf(
                'The Eloquent windowed relation batch pushes down only an offset or cursor (keyset) '
                . 'window (the Relationship Queries profile pins the included page to page 1); got %s.',
                \get_debug_type($window),
            ));
        }

        // A polymorphic relation spans related types with no single scoped query — the window
        // batcher never routes one here (it skips relatedTypes > 1); guard defensively.
        if (\count($relation->relatedTypes()) !== 1) {
            throw new \LogicException(\sprintf(
                'The Eloquent windowed relation batch cannot push down the polymorphic relationship "%s": '
                . 'its members span types with no shared scoped query, and the Relationship Queries profile '
                . 'never windows a polymorphic to-many.',
                $relation->name(),
            ));
        }

        $models = $this->eloquentModels($parents);
        if ($models === []) {
            return new RelatedBatch([]);
        }

        $eager = $this->eagerRelation($models[0], $relation);
        \assert($eager !== null);

        $method = $this->relationMethod($relation);

        // Filters + sort push down through the shared applier onto the relation's own eager
        // query (the SAME handlers the related endpoint uses, so an unknown filter/sort key is
        // the endpoint's same 400). The relation's own get() adds the correct projection
        // (related.* plus, for a belongsToMany, the aliased pivot columns), so the SELECT is
        // left untouched here — overriding it would drop the FK/pivot the partition needs.
        $this->replaceMethodOrder($eager->getQuery(), $relation, $criteria);
        [$filterHandler, $sortHandler] = $this->handlersFor($eager, $models[0], $relation);
        $this->applier->apply($criteria, $eager->getQuery(), $filterHandler, $sortHandler);

        // The deterministic primary-key tiebreak, appended AFTER the relation order so ties
        // resolve by id ASC — byte-identical to the witness's `withPkTiebreak`, so the SQL
        // ROW_NUMBER order and the witness's PHP stable sort select the SAME members on a tie.
        $related = $eager->getRelated();
        $eager->getQuery()->orderBy($related->qualifyColumn($related->getKeyName()), 'asc');

        $countable = $criteria->wantsCount;
        $limit = $window->limit;

        // A real offset (a non-include caller) rides the group-limit's own `laravel_row >
        // offset` bound; the profile pins page 1, so offset is 0 in practice.
        if ($window->offset > 0) {
            $eager->getQuery()->offset($window->offset);
        }

        // The window as a group-limit: a multi-parent eager relation's parent does not exist,
        // so limit() routes to groupLimit(PARTITION BY <existence compare key>). A count-free
        // relation probes one extra row per partition for the hasMore signal.
        $eager->limit($countable ? $limit : $limit + 1);

        // Eloquent's own eager pipeline: ONE group-limit query for the whole page, then the
        // ORM-correct dictionary partition — run over lightweight CLONES of the parents, NOT the
        // real ones. A clone keeps the key attributes `match()` reads, so the partition is
        // identical, but the windowed page (including the count-free `limit + 1` probe row) is
        // `setRelation()`'d onto the clones' relation cache — never the caller's models. Writing
        // it back onto the real parents (`initRelation`/`match` on `$models`) would flip their
        // `relationLoaded()` true and leave the shared relation cache holding the trimmed probe
        // page, corrupting a column-sharing sibling relation and contradicting the out-of-band
        // contract the batcher + WindowedRelationshipLinkage stake. The page reaches
        // the wire through the relationship-linkage seam; the parents stay untouched.
        $clones = \array_map(static fn(Model $model): Model => clone $model, $models);
        $clones = EagerMatch::run($eager, $clones, $method);

        // A countable relation's per-parent total is the SAME grouped, filtered COUNT the
        // ?withCount path builds (zero-filled for an empty partition).
        $totals = $countable
            ? $this->countRelated($parentType, $parents, $relation, $criteria, $request)
            : [];

        $encoder = $this->encoderFor($parentType);

        $results = [];
        foreach ($clones as $model) {
            $matched = $model->getRelation($method);
            $items = $matched instanceof EloquentCollection ? \array_values($matched->all()) : [];
            $wireId = $this->wireId($model, $encoder);

            if ($countable) {
                // The group-limit already bounded the partition to `limit` rows.
                $results[$wireId] = new CollectionResult(
                    \array_slice($items, 0, $limit),
                    total: $totals[$wireId] ?? 0,
                    windowed: true,
                );

                continue;
            }

            // Count-free: the (limit + 1)-th row past the window proves a further page — drop it
            // and report hasMore.
            $hasMore = \count($items) > $limit;

            $results[$wireId] = new CollectionResult(
                $hasMore ? \array_slice($items, 0, $limit) : $items,
                total: null,
                windowed: true,
                hasMore: $hasMore,
            );
        }

        return new RelatedBatch($results);
    }

    /**
     * Windows a CURSOR (keyset) included relation to a first cursor page per parent —
     * the companion to {@see fetchWindowedBatch()} for a boundaryless
     * {@see CursorWindow}. An include carries no cursor token, so each parent's page is
     * the first N rows under the keyset sort + id tiebreak.
     *
     * It collapses to ONE group-limit query per relation ({@see fetchCursorWindow()}) —
     * `ROW_NUMBER() OVER (PARTITION BY <parent FK> ORDER BY <forced NULL=largest keyset>)`
     * capped at `limit + 1` per partition — exactly like the offset batch, gated the SAME
     * way (a monomorphic relation with an Eloquent method). The ONLY difference is the
     * order: the resolved {@see \haddowg\JsonApi\Collection\Keyset\KeysetColumn} list (the
     * active sort + the deduped PK tiebreak, whose direction rides the last active
     * directive — NOT a hardcoded id ASC) via {@see EloquentKeyset::orderBy()}, whose raw
     * `CASE … IS NULL …` term composes verbatim into the window's `OVER (… ORDER BY …)`.
     * Each partition mints its forward cursor from its boundary row through the SAME shared
     * {@see \haddowg\JsonApi\Collection\Keyset\CursorTokenMinter} the per-parent path uses,
     * so the batched include is byte-identical to the in-memory witness.
     *
     * A relation that cannot push down as one partitioned window — polymorphic, no Eloquent
     * method, or a bounded (non-first) page — falls back to
     * {@see fetchCursorBatchPerParent()}: the per-parent keyset loop that is also the
     * related-collection endpoint's path (a real keyset LIMIT push-down, never a PHP window).
     *
     * @param list<object> $parents
     */
    private function fetchWindowedCursorBatch(
        string $parentType,
        array $parents,
        RelationInterface $relation,
        CollectionCriteria $criteria,
        JsonApiRequestInterface $request,
        CursorWindow $window,
    ): RelatedBatch {
        return $this->fetchCursorWindow($parentType, $parents, $relation, $criteria, $window)
            ?? $this->fetchCursorBatchPerParent($parentType, $parents, $relation, $criteria, $request);
    }

    /**
     * The single-query cursor window — the N→1 collapse of {@see fetchWindowedCursorBatch()},
     * mirroring the offset {@see fetchWindowedBatch()} group-limit path. Returns the batch
     * on success, or `null` when the relation cannot push down as one partitioned window
     * (the caller then falls back to the per-parent loop):
     *  - a polymorphic relation (its members span types with no single scoped query);
     *  - a bounded page (a `page[after]`/`page[before]` boundary — an include is always a
     *    boundaryless FIRST page, so there is NO keyset WHERE here; a bounded window is the
     *    per-parent endpoint's concern, which owns {@see EloquentKeyset::applyAfter()});
     *  - a relation resolving to no Eloquent method (a computed/`extractUsing` view).
     *
     * The window is ordered by the resolved keyset columns (the SAME {@see KeysetResolver}
     * the per-parent path resolves from, so SQL and the in-memory witness cannot drift), the
     * order composed onto the relation's own eager query so it flows verbatim into the
     * group-limit's `OVER (… ORDER BY …)`. Filters push down first ({@see filtersOnly()} —
     * the keyset owns the order). A cursor page is count-free by definition, so the partition
     * is bounded to `limit + 1` for the `hasMore` probe. The match runs over CLONES of the
     * parents, never the caller's models (exactly as the offset path), so the trimmed probe
     * page never lands on a shared relation cache.
     *
     * @param list<object> $parents
     *
     * @return RelatedBatch|null the batch, or `null` to fall back to the per-parent loop
     */
    private function fetchCursorWindow(
        string $parentType,
        array $parents,
        RelationInterface $relation,
        CollectionCriteria $criteria,
        CursorWindow $window,
    ): ?RelatedBatch {
        // Gated identically to the offset group-limit push-down: only a monomorphic
        // relation with an Eloquent method partitions as one window. A bounded page keeps
        // the keyset WHERE the per-parent path owns, so it is excluded here too.
        if (\count($relation->relatedTypes()) !== 1) {
            return null;
        }
        if ($window->after !== null || $window->before !== null) {
            return null;
        }

        $models = $this->eloquentModels($parents);
        if ($models === []) {
            return new RelatedBatch([]);
        }

        $eager = $this->eagerRelation($models[0], $relation);
        if ($eager === null) {
            return null;
        }

        $method = $this->relationMethod($relation);
        $related = $eager->getRelated();

        // The keyset columns (active sort + the deduped PK tiebreak) from the ONE resolver
        // the per-parent keyset path (runCursor) and the in-memory witness use — the PK
        // tiebreak direction rides the last active directive, NOT a hardcoded id ASC.
        [$columns, $paths] = $this->applier->keysetColumns($criteria, $this->keysetResolver->resolve(
            $criteria->queryParameters->sort,
            $criteria->sorts,
            $criteria->defaultSort,
            $related->getKeyName(),
            request: $criteria->request,
        ));

        // Filters only (the keyset owns the order), then the forced NULL=largest keyset
        // ORDER BY onto the relation's own eager query — the raw `CASE … IS NULL …` term
        // composes verbatim into the group-limit's `OVER (… ORDER BY …)`. NO applyAfter: an
        // include is a boundaryless first page. The relation's get() adds the correct
        // projection (related.* plus, for a belongsToMany, the aliased pivot columns), so
        // the SELECT is left untouched — overriding it would drop the FK/pivot the partition
        // needs.
        $this->replaceMethodOrder($eager->getQuery(), $relation, $criteria);
        [$filterHandler, $sortHandler] = $this->handlersFor($eager, $models[0], $relation);
        $pivot = $eager instanceof EloquentBelongsToMany && $this->pivotRelation($models[0], $relation) !== null ? $eager : null;
        $this->applier->apply($this->filtersOnly($criteria), $eager->getQuery(), $filterHandler, $sortHandler);
        $keyset = new EloquentKeyset($related, $paths !== null ? $sortHandler->forPaths($paths) : $sortHandler, $pivot?->getTable());
        $keyset->orderBy($eager->getQuery(), $columns);

        // A cursor page is count-free by definition (a CursorPaginator never counts), so the
        // window always probes limit + 1 per partition for the hasMore signal.
        $limit = $window->limit;
        $eager->limit($limit + 1);

        // ONE group-limit query for the whole page, matched onto lightweight CLONES so the
        // windowed (limit + 1)-probe page is setRelation'd onto the clones, never the
        // caller's models — identical to the offset path's clone discipline.
        $clones = \array_map(static fn(Model $model): Model => clone $model, $models);
        $clones = EagerMatch::run($eager, $clones, $method);

        // The SAME row → keyset-value reader the per-parent path (runCursor) mints with, so
        // the single-window tokens are byte-identical to the per-parent tokens.
        $readValue = static fn(object $row, string $column): string|int|float|bool|null => CursorTokenMinter::coerce(self::keysetValue($row, $column, $pivot));

        $encoder = $this->encoderFor($parentType);

        $results = [];
        foreach ($clones as $model) {
            $matched = $model->getRelation($method);
            $items = $matched instanceof EloquentCollection ? \array_values($matched->all()) : [];

            // The (limit + 1)-th row past the window proves a further page — drop it and
            // report hasMore, exactly as runCursor's over-fetch does before minting.
            $hasSurplus = \count($items) > $limit;
            $page = $hasSurplus ? \array_slice($items, 0, $limit) : $items;

            $results[$this->wireId($model, $encoder)] = $this->mintSelected(
                $keyset,
                $columns,
                \array_values($page),
                fn(array $columns, array $page, callable $readValue): CursorCollectionResult => $this->minter->mint($window, $columns, $page, $hasSurplus, $readValue),
                $readValue,
            );
        }

        return new RelatedBatch($results);
    }

    /**
     * The per-parent cursor batch — the FALLBACK for a relation the single-query
     * {@see fetchCursorWindow()} cannot partition as one window (polymorphic, no Eloquent
     * method, or a bounded page). It loops the parent-scoped {@see fetchRelatedCollection()}
     * keyset path ({@see runCursor()}) once per parent, minting each parent's forward cursor
     * from its boundary row via the shared
     * {@see \haddowg\JsonApi\Collection\Keyset\CursorTokenMinter}. Each is a real per-parent
     * keyset LIMIT push-down, not a PHP window; this is also the very path the
     * related-collection endpoint runs, so the two stay byte-identical.
     *
     * @param list<object> $parents
     */
    private function fetchCursorBatchPerParent(
        string $parentType,
        array $parents,
        RelationInterface $relation,
        CollectionCriteria $criteria,
        JsonApiRequestInterface $request,
    ): RelatedBatch {
        if (\count($relation->relatedTypes()) !== 1) {
            throw new \LogicException(\sprintf(
                'The Eloquent windowed relation batch cannot push down the polymorphic relationship "%s": '
                . 'its members span types with no shared scoped query, and the Relationship Queries profile '
                . 'never windows a polymorphic to-many.',
                $relation->name(),
            ));
        }

        $models = $this->eloquentModels($parents);
        if ($models === []) {
            return new RelatedBatch([]);
        }

        $relatedType = $relation->relatedTypes()[0];
        $encoder = $this->encoderFor($parentType);

        $results = [];
        foreach ($models as $model) {
            $results[$this->wireId($model, $encoder)] = $this->fetchRelatedCollection(
                $relatedType,
                $model,
                $relation,
                $criteria,
                $request,
            );
        }

        return new RelatedBatch($results);
    }

    /**
     * `?withCount`: ONE grouped, pushed-down count for the whole page of parents
     * (`loadCount`-shaped). Eloquent's `withCount()` compiles a correlated
     * `COUNT` subquery column per relation, so a single `SELECT` over the parents yields
     * every parent's cardinality — `0` for the empty ones (auto zero-fill; every queried
     * parent yields a row). The relation's `relatedQuery[<rel>][filter]` pushes into the
     * subquery through the shared applier, so a `?withCount`-named relation that also
     * carries a filter counts the SAME set the related endpoint would page.
     *
     * Keyed by each parent's wire id (its primary key as a string — encoded first when the
     * type declares an id encoder — the value the serializer's `getId()` reports for the
     * standard resource), so the count batcher reconciles each count back to its parent. A
     * relation with no Eloquent method, or a page with no models, reports the empty map
     * (the caller then supplies no count).
     *
     * @return array<int|string, int>
     */
    public function countRelated(
        string $type,
        array $parents,
        RelationInterface $relation,
        CollectionCriteria $criteria,
        JsonApiRequestInterface $request,
    ): array {
        $models = $this->eloquentModels($parents);
        if ($models === []) {
            return [];
        }

        // Reuse the eager-relation guard (as the batch / to-one-match seams do): a name with
        // no Eloquent method — OR an existing method that does not return an Eloquent Relation
        // (e.g. a plain helper colliding with a countable relation's name) — reports the empty
        // map rather than letting withCount() throw a 500, keeping countRelated's degradation
        // contract aligned with the other seams.
        // A computed relation (no Eloquent relation method) has no query to count, so count the
        // members it computes, filtered as the related endpoint filters them.
        if ($this->eagerRelation($models[0], $relation) === null) {
            $encoder = $this->encoderFor($type);
            $counts = [];
            foreach ($models as $model) {
                $counts[$this->wireId($model, $encoder)] = \count($this->computedMembers($criteria, $model, $relation, $request));
            }

            return $counts;
        }

        $method = $this->relationMethod($relation);
        $countAttribute = $method . '_count';
        $keys = \array_map(StoredKey::keyOf(...), $models);

        // Push the relation's relatedQuery filters into the correlated COUNT subquery via
        // the shared applier — the subquery Builder is filtered exactly as the related
        // endpoint filters its page. An empty criteria leaves the count as raw membership.
        //
        // Request the count column under an EXPLICIT alias (`<method> as <method>_count`)
        // rather than letting withCount() derive it: Eloquent names the default alias
        // `Str::snake("$name count")`, so a camelCase relation method (`blogPosts`) yields
        // `blog_posts_count`, which `getAttribute("blogPosts_count")` would miss (null →
        // coerced to 0) — a silent 0 on every multi-word relation. The alias pins the column
        // to exactly the attribute read below.
        $counted = $models[0]->newQuery()
            ->whereKey($keys)
            ->withCount([$method . ' as ' . $countAttribute => function (Builder $subQuery) use ($criteria, $models, $relation): void {
                $this->applyCountCriteria($subQuery, $criteria, $this->pivotRelation($models[0], $relation));
            }])
            ->get();

        $encoder = $this->encoderFor($type);

        $counts = [];
        foreach ($counted as $model) {
            /** @var mixed $count */
            $count = $model->getAttribute($countAttribute);
            $counts[$this->wireId($model, $encoder)] = \is_numeric($count) ? (int) $count : 0;
        }

        // Zero-fill any parent the query somehow did not return (belt and braces — whereKey
        // returns every loaded parent, so withCount already zero-fills the empty ones).
        foreach ($models as $model) {
            $counts[$this->wireId($model, $encoder)] ??= 0;
        }

        return $counts;
    }

    /**
     * Whether the single related object of a filtered monomorphic to-one survives the
     * criteria's filters — a `SELECT 1 … WHERE id = ? AND <filters>` existence probe pushed
     * down to SQL. When it returns `false` the handler nulls the to-one (renders
     * `data: null`); `true` renders it unchanged. A non-model target cannot be probed, so it
     * is treated as matching (never silently dropped).
     */
    public function relatedToOneMatches(
        string $relatedType,
        object $related,
        RelationInterface $relation,
        CollectionCriteria $criteria,
        JsonApiRequestInterface $request,
    ): bool {
        if (!$related instanceof Model) {
            return true;
        }

        $query = $this->applier->apply(
            $this->filtersOnly($criteria),
            $related->newQuery()->whereKey(StoredKey::keyOf($related)),
            $this->filterHandler,
            $this->sortHandler,
        );

        return $query->exists();
    }

    /**
     * The batched to-one match over a page of parents — the include/primary path of the
     * `relatedQuery[<toOneRel>][filter]` profile, run without N+1: Eloquent's
     * eager pipeline loads every parent's to-one target in ONE query, then a single
     * `WHERE id IN (…) AND <filters>` intersects the distinct targets against the filter. A
     * parent whose target is null, or whose target falls outside the matching set, maps to
     * `false`; keyed by each parent's wire id (encoded when the type declares an id
     * encoder). A relation with no Eloquent method falls back to the neutral all-match
     * default.
     *
     * @return array<string, bool>
     */
    public function relatedToOneMatchesBatch(
        string $parentType,
        array $parents,
        RelationInterface $relation,
        CollectionCriteria $criteria,
        JsonApiRequestInterface $request,
    ): array {
        $models = $this->eloquentModels($parents);
        if ($models === []) {
            return [];
        }

        $eager = $this->eagerRelation($models[0], $relation);
        if ($eager === null) {
            return parent::relatedToOneMatchesBatch($parentType, $parents, $relation, $criteria, $request);
        }

        $method = $this->relationMethod($relation);
        $models = EagerMatch::run($eager, $models, $method);

        $encoder = $this->encoderFor($parentType);

        // Collect each parent's target key (wire-keyed, so it matches the serializer's
        // getId()), and the distinct targets to probe (keyed by their raw storage key —
        // internal to this method, never compared to a serializer id).
        $parentTargetKey = [];
        $targets = [];
        foreach ($models as $model) {
            $target = $model->getRelation($method);
            $wireId = $this->wireId($model, $encoder);

            if ($target instanceof Model) {
                $targetKey = StoredKey::comparable(StoredKey::keyOf($target)) ?? '';
                $parentTargetKey[$wireId] = $targetKey;
                $targets[$targetKey] = $target;
            } else {
                $parentTargetKey[$wireId] = null;
            }
        }

        // One filter probe over the distinct targets → the set of matching target keys.
        $matchingKeys = [];
        if ($targets !== []) {
            $sample = \array_values($targets)[0];
            $probe = $this->applier->apply(
                $this->filtersOnly($criteria),
                $sample->newQuery()->whereKey(\array_keys($targets)),
                $this->filterHandler,
                $this->sortHandler,
            );
            foreach ($probe->get() as $row) {
                $matchingKeys[StoredKey::comparable(StoredKey::keyOf($row)) ?? ''] = true;
            }
        }

        $matches = [];
        foreach ($parentTargetKey as $wireId => $targetKey) {
            $matches[$wireId] = $targetKey !== null && isset($matchingKeys[$targetKey]);
        }

        return $matches;
    }

    /**
     * The existing pivot meta for a `belongsToMany` relation's current members —
     * `relatedId => [pivotField => wire value]` — read straight off Eloquent's pivot
     * accessor. It loads the relation's members (which hydrates the pivot
     * onto each), then reads each declared pivot field off the pivot model by its
     * `column ?? name`. The one seam the in-memory witness cannot model (it returns `[]`),
     * so a stored pivot row folds under an incoming member's linkage `meta` on the Eloquent
     * provider only.
     *
     * Returns `[]` for a non-pivot relation, a pivot relation that declares no pivot fields,
     * a relation with no Eloquent `belongsToMany` method, or a non-model parent — every
     * incoming member is then treated as new (create context).
     *
     * @return array<string, array<string, mixed>>
     */
    /**
     * Reads the related rows whose foreign key holds one of the parents' keys, under the
     * related model's global scopes. A windowed read is bounded per parent in one
     * `ROW_NUMBER() OVER (PARTITION BY <foreign key> ...)` query, as a mapped to-many's first
     * pages are, unless a cursor page carries a boundary, when each parent's page is its own
     * keyset query. An unwindowed read is one query partitioned by the foreign key.
     */
    public function fetchByForeignKey(
        string $relatedType,
        RelationInterface $relation,
        ForeignKey $foreignKey,
        ForeignKeyParents $parents,
        CollectionCriteria $criteria,
        JsonApiRequestInterface $request,
    ): RelatedBatch {
        if ($parents->isEmpty()) {
            return new RelatedBatch([]);
        }

        $scope = $this->foreignKeyScope($relatedType, $foreignKey, $parents);
        $window = $criteria->window;

        // A parent whose forms an id encoder makes differ has no one expression to partition
        // its rows by, so each such page is read on its own.
        if ($window instanceof CursorWindow) {
            return $window->after === null && $window->before === null && !$scope->split
                ? $this->foreignKeyCursorWindow($relatedType, $scope, $criteria, $window)
                : $this->foreignKeyPages($relatedType, $scope, $parents, $criteria, $window);
        }
        if ($window instanceof OffsetWindow && $scope->split) {
            return $this->foreignKeyOffsetPages($relatedType, $relation, $foreignKey, $scope, $parents, $criteria, $window, $request);
        }

        $builder = $this->foreignKeyQuery($relatedType, $scope);
        $builder = $this->applier->apply($criteria, $builder, $this->filterHandler, $this->sortHandler);

        if ($window instanceof OffsetWindow) {
            $related = $builder->getModel();
            $builder->orderBy($related->qualifyColumn($related->getKeyName()), 'asc');
            if ($window->offset > 0) {
                $builder->offset($window->offset);
            }

            $countable = $criteria->wantsCount;
            $builder->getQuery()->groupLimit($countable ? $window->limit : $window->limit + 1, $scope->partition($builder->getQuery()->getGrammar()));
            $totals = $countable ? $this->countByForeignKey($relatedType, $relation, $foreignKey, $parents, $criteria, $request) : [];

            $results = [];
            foreach ($this->partitionByForeignKey($builder->get()->all(), $scope) as $wireId => $items) {
                $hasMore = !$countable && \count($items) > $window->limit;
                $results[$wireId] = new CollectionResult(
                    \array_slice($items, 0, $window->limit),
                    total: $countable ? ($totals[$wireId] ?? 0) : null,
                    windowed: true,
                    hasMore: $hasMore,
                );
            }

            return new RelatedBatch($results);
        }

        $results = [];
        foreach ($this->partitionByForeignKey($builder->get()->all(), $scope) as $wireId => $items) {
            $results[$wireId] = $this->windowExecutor->run(
                null,
                countable: $criteria->wantsCount,
                all: static fn(): array => $items,
                count: static fn(): int => \count($items),
                page: static fn(int $offset, int $limit): array => \array_slice($items, $offset, $limit),
                probe: static fn(int $offset, int $limit): array => \array_slice($items, $offset, $limit),
            );
        }

        return new RelatedBatch($results);
    }

    /**
     * Counts each parent's related rows whose foreign key holds its key, over `$criteria`'s
     * filters and the related model's global scopes, in one grouped query. A parent with no
     * rows counts `0`.
     */
    public function countByForeignKey(
        string $relatedType,
        RelationInterface $relation,
        ForeignKey $foreignKey,
        ForeignKeyParents $parents,
        CollectionCriteria $criteria,
        JsonApiRequestInterface $request,
    ): array {
        $counts = \array_fill_keys($parents->wireIds(), 0);
        if ($parents->isEmpty()) {
            return $counts;
        }

        $scope = $this->foreignKeyScope($relatedType, $foreignKey, $parents);
        $builder = $this->applier->apply($this->filtersOnly($criteria), $this->foreignKeyQuery($relatedType, $scope), $this->filterHandler, $this->sortHandler);

        $base = $builder->toBase();
        $partition = $scope->partition($base->getGrammar());
        $rows = $base
            ->select([$partition instanceof Expression ? new Expression($partition->getValue($base->getGrammar()) . ' as jsonapi_parent') : $partition . ' as jsonapi_parent'])
            ->selectRaw('count(*) as jsonapi_count')
            ->groupBy($partition)
            ->get();

        foreach ($rows as $row) {
            $row = (array) $row;
            $wireId = $scope->parentOfStored($row['jsonapi_parent'] ?? null);
            if ($wireId !== null) {
                $counts[$wireId] += \is_numeric($row['jsonapi_count'] ?? null) ? (int) $row['jsonapi_count'] : 0;
            }
        }

        return $counts;
    }

    /**
     * The first cursor page of each parent's rows in one `ROW_NUMBER` query, ordered by the
     * resolved keyset columns and probed one row past the page, each partition minted as its
     * related endpoint mints its first page.
     */
    private function foreignKeyCursorWindow(string $relatedType, ForeignKeyScope $scope, CollectionCriteria $criteria, CursorWindow $window): RelatedBatch
    {
        $builder = $this->foreignKeyQuery($relatedType, $scope);
        $related = $builder->getModel();
        [$columns, $paths] = $this->applier->keysetColumns($criteria, $this->keysetResolver->resolve(
            $criteria->queryParameters->sort,
            $criteria->sorts,
            $criteria->defaultSort,
            $related->getKeyName(),
            request: $criteria->request,
        ));

        $this->applier->apply($this->filtersOnly($criteria), $builder, $this->filterHandler, $this->sortHandler);
        $keyset = new EloquentKeyset($related, $paths !== null ? $this->sortHandler->forPaths($paths) : $this->sortHandler);
        $keyset->orderBy($builder, $columns);
        $builder->getQuery()->groupLimit($window->limit + 1, $scope->partition($builder->getQuery()->getGrammar()));

        $readValue = static fn(object $row, string $keysetColumn): string|int|float|bool|null => CursorTokenMinter::coerce(self::keysetValue($row, $keysetColumn, null));

        $results = [];
        foreach ($this->partitionByForeignKey($builder->get()->all(), $scope) as $wireId => $items) {
            $hasSurplus = \count($items) > $window->limit;
            $results[$wireId] = $this->mintSelected(
                $keyset,
                $columns,
                \array_values(\array_slice($items, 0, $window->limit)),
                fn(array $columns, array $page, callable $readValue): CursorCollectionResult => $this->minter->mint($window, $columns, $page, $hasSurplus, $readValue),
                $readValue,
            );
        }

        return new RelatedBatch($results);
    }

    /**
     * Each parent's offset page read on its own, for a polymorphic foreign key whose stored forms
     * an id encoder makes differ, so no one expression partitions a parent's rows.
     */
    private function foreignKeyOffsetPages(string $relatedType, RelationInterface $relation, ForeignKey $foreignKey, ForeignKeyScope $scope, ForeignKeyParents $parents, CollectionCriteria $criteria, OffsetWindow $window, JsonApiRequestInterface $request): RelatedBatch
    {
        $countable = $criteria->wantsCount;
        $totals = $countable ? $this->countByForeignKey($relatedType, $relation, $foreignKey, $parents, $criteria, $request) : [];
        $results = [];
        foreach ($parents->wireIds() as $wireId) {
            $builder = $this->applier->apply($criteria, $this->foreignKeyQuery($relatedType, $scope->only($wireId)), $this->filterHandler, $this->sortHandler);
            $related = $builder->getModel();
            $builder->orderBy($related->qualifyColumn($related->getKeyName()), 'asc')->offset($window->offset)->limit($countable ? $window->limit : $window->limit + 1);
            $items = \array_values($builder->get()->all());
            $results[$wireId] = new CollectionResult(
                \array_slice($items, 0, $window->limit),
                total: $countable ? ($totals[$wireId] ?? 0) : null,
                windowed: true,
                hasMore: !$countable && \count($items) > $window->limit,
            );
        }

        return new RelatedBatch($results);
    }

    /**
     * Each parent's cursor page read on its own, as one keyset query scoped by the foreign
     * key: the fallback for a page bounded by `page[after]` or `page[before]`, or for a
     * polymorphic foreign key whose stored forms an id encoder makes differ.
     */
    private function foreignKeyPages(string $relatedType, ForeignKeyScope $scope, ForeignKeyParents $parents, CollectionCriteria $criteria, CursorWindow $window): RelatedBatch
    {
        $results = [];
        foreach ($parents->wireIds() as $wireId) {
            $results[$wireId] = $this->runCursor($this->foreignKeyQuery($relatedType, $scope->only($wireId)), $criteria, $window);
        }

        return new RelatedBatch($results);
    }

    /**
     * A query of the related model, with its global scopes, narrowed to the rows `$scope` holds.
     *
     * @return Builder<Model>
     */
    private function foreignKeyQuery(string $relatedType, ForeignKeyScope $scope): Builder
    {
        $builder = $this->newQuery($relatedType);
        $builder->select($builder->getModel()->qualifyColumn('*'));

        return $scope->apply($builder);
    }

    /**
     * How the rows of `$relatedType` hold the parents' keys through `$foreignKey`.
     *
     * @throws \LogicException when a to-one foreign key names no `BelongsTo` of the related model
     */
    private function foreignKeyScope(string $relatedType, ForeignKey $foreignKey, ForeignKeyParents $parents): ForeignKeyScope
    {
        $parentClass = $this->modelByType[$parents->type] ?? null;

        return ForeignKeyScope::of($this->newQuery($relatedType)->getModel(), $relatedType, $foreignKey, $parents, $this->encoderFor($parents->type), $parentClass !== null ? (new $parentClass())->getMorphClass() : null);
    }

    /**
     * The `BelongsTo` `$model` declares as `$method`, or `null` when it declares none.
     *
     * @return BelongsTo<Model, Model>|null
     */
    public static function belongsToOf(Model $model, string $method): ?BelongsTo
    {
        if (!\method_exists($model, $method)) {
            return null;
        }

        $relation = $model->{$method}();

        return $relation instanceof BelongsTo ? $relation : null;
    }

    /**
     * `$rows` grouped by the parent their foreign key attribute holds, in query order. A row
     * of no parent is dropped.
     *
     * @param array<array-key, mixed> $rows
     *
     * @return array<string, list<object>>
     */
    private function partitionByForeignKey(array $rows, ForeignKeyScope $scope): array
    {
        $partitions = [];
        foreach ($rows as $row) {
            if (!$row instanceof Model) {
                continue;
            }
            $wireId = $scope->parentOf($row);
            if ($wireId !== null) {
                $partitions[$wireId][] = $row;
            }
        }

        return $partitions;
    }

    /**
     * Queries an identified `MorphToMany` declared with `identifiedByRows()` in SQL, from its
     * link-row fields alone: the rows of its `through()` model whose owner field is the parent,
     * whose type field holds a counted stored type or a narrowed type's admitted id, filtered
     * and sorted on their row columns, tie-broken as core sets, then paged, each row mapped to
     * its member by the query. A relation declared with an `identifiedBy()` closure, whose rows
     * only the closure can read, is queried in memory.
     */
    public function queryLinkRows(mixed $parent, MorphToMany $relation, LinkRowQuery $query, JsonApiRequestInterface $request): CollectionResult
    {
        $fields = $query->fields;
        if ($fields === null || !$parent instanceof Model || !\is_a($fields->through, Model::class, true)) {
            return (new InMemoryLinkRows())->queryLinkRows($parent, $relation, $query, $request);
        }

        $builder = $this->linkRowsOf($parent, $fields);
        $row = $builder->getModel();
        $type = $row->qualifyColumn($fields->type);
        $id = $row->qualifyColumn($fields->id);
        $builder->whereNotNull($id)->where(static function (Builder $counted) use ($query, $type, $id): void {
            $counted->whereIn($type, $query->typeValues());
            foreach ($query->admittedIds() as $value => $ids) {
                $counted->orWhere(static fn(Builder $admitted): Builder => $admitted->where($type, $value)->whereIn($id, $ids));
            }
        });

        $filters = $this->filterHandler->forRows();
        foreach ($query->filters as $directive) {
            $builder = $filters->apply($directive->filter, $builder, $directive->value);
        }

        $builder = $this->sortHandler->forRows()->apply(\array_map(
            static fn(SortDirective $directive): SortDirective => $directive->sort instanceof SortByField
                ? new SortDirective(SortByField::make($directive->sort->key(), LinkRowQuery::PIVOT_PREFIX . LinkRowQuery::rowColumn($directive->sort->column)), $directive->descending)
                : $directive,
            $query->sorts,
        ), $builder);
        foreach ($query->tiebreak() as $field) {
            $builder->orderBy($row->qualifyColumn($field));
        }

        $members = static fn(EloquentCollection $rows): array => \array_values(\array_filter(
            \array_map($query->member(...), $rows->all()),
            static fn(?IdentifiedMember $member): bool => $member !== null,
        ));

        return $this->windowExecutor->run(
            $query->window,
            countable: $query->countable,
            all: static fn(): array => $members($builder->get()),
            count: static fn(): int => (clone $builder)->reorder()->count(),
            page: static fn(int $offset, int $limit): array => $members((clone $builder)->offset($offset)->limit($limit)->get()),
            probe: static fn(int $offset, int $limit): array => $members((clone $builder)->offset($offset)->limit($limit)->get()),
        );
    }

    /**
     * One key-only read of the `through()` model for every parent in the batch: the owner,
     * type and id columns of the rows owned by one of the parents whose type is one of
     * `$types`, grouped back to each parent's position.
     */
    public function linkRowKeys(array $parents, MorphToMany $relation, array $types, JsonApiRequestInterface $request): array
    {
        $keys = \array_fill_keys(\array_keys($parents), []);
        $fields = $relation->linkRowFields();
        $models = \array_filter($parents, static fn(mixed $parent): bool => $parent instanceof Model);
        if ($fields === null || $models === [] || !\is_a($fields->through, Model::class, true)) {
            return $keys;
        }

        $stored = [];
        foreach ($types as $type) {
            \array_push($stored, ...$fields->storedValues($type));
        }

        [$builder, $ownerColumn, $ownerKey] = $this->linkRowsOwnedBy(\array_values($models), $fields);
        $row = $builder->getModel();
        $typeColumn = $row->qualifyColumn($fields->type);
        $idColumn = $row->qualifyColumn($fields->id);
        $read = $builder->whereIn($typeColumn, $stored)->whereNotNull($idColumn)
            ->distinct()
            ->get([$ownerColumn . ' as owner_key', $typeColumn . ' as type_value', $idColumn . ' as id_value']);

        $found = [];
        foreach ($read as $keyRow) {
            $owner = StoredKey::comparable($keyRow->getAttribute('owner_key'));
            $value = $keyRow->getAttribute('type_value');
            $id = $keyRow->getAttribute('id_value');
            $type = \is_string($value) || \is_int($value) ? $fields->memberType($value) : null;
            if ($owner !== null && $type !== null && (\is_int($id) || (\is_string($id) && $id !== ''))) {
                $found[$owner][$type][(string) $id] ??= $id;
            }
        }

        foreach ($models as $position => $parent) {
            $key = StoredKey::comparable($ownerKey($parent));
            $held = $key !== null ? $found[$key] ?? [] : [];
            foreach ($types as $type) {
                if (isset($held[$type])) {
                    $keys[$position][$type] = \array_values($held[$type]);
                }
            }
        }

        return $keys;
    }

    /**
     * The rows of the `through()` model whose owner field points at `$parent`.
     *
     * @return Builder<Model>
     */
    private function linkRowsOf(Model $parent, LinkRowFields $fields): Builder
    {
        return $this->linkRowsOwnedBy([$parent], $fields)[0];
    }

    /**
     * The rows of the `through()` model owned by one of `$parents`, through the `belongsTo` or
     * `morphTo` the owner field names on the row model, else an owner field holding the
     * parent's key, with the qualified owner column and how to read a parent's key for it.
     *
     * @param non-empty-list<Model> $parents
     *
     * @return array{Builder<Model>, string, \Closure(Model): mixed}
     */
    private function linkRowsOwnedBy(array $parents, LinkRowFields $fields): array
    {
        $class = $fields->through;
        \assert(\is_a($class, Model::class, true));
        $row = new $class();
        $builder = $row->newQuery();

        $owner = \method_exists($row, $fields->owner) ? $row->{$fields->owner}() : null;
        if ($owner instanceof MorphTo) {
            $column = $row->qualifyColumn($owner->getForeignKeyName());
            $builder->where($row->qualifyColumn($owner->getMorphType()), $parents[0]->getMorphClass());

            return [$builder->whereIn($column, \array_map(StoredKey::keyOf(...), $parents)), $column, StoredKey::keyOf(...)];
        }
        // The owner's key as stored, read past its cast, is what the row's column holds.
        if ($owner instanceof BelongsTo) {
            $column = $row->qualifyColumn($owner->getForeignKeyName());
            $ownerKey = $owner->getOwnerKeyName();
            $read = static fn(Model $parent): mixed => StoredKey::on($parent, $ownerKey);

            return [$builder->whereIn($column, \array_map($read, $parents)), $column, $read];
        }

        $column = $row->qualifyColumn($fields->owner);

        return [$builder->whereIn($column, \array_map(StoredKey::keyOf(...), $parents)), $column, StoredKey::keyOf(...)];
    }

    /**
     * The stored pivot rows of `$parent`'s pivot `$relation`, which the validator folds under
     * an incoming member's meta: {@see fetchRelatedPivotMap()}, or `[]` for a relation this
     * provider doesn't query over a join.
     */
    public function fetchRelationshipPivot(string $type, object $parent, RelationInterface $relation): array
    {
        $relatedType = $relation->relatedTypes()[0] ?? null;
        if ($relatedType === null || !$this->supportsPivot($relatedType, $relation)) {
            return [];
        }

        return $this->fetchRelatedPivotMap($type, $relatedType, $parent, $relation);
    }

    /**
     * A `belongsToMany` declaring stored pivot fields, over one related type, is read over its
     * Eloquent `belongsToMany` join.
     */
    public function supportsPivot(string $relatedType, RelationInterface $relation): bool
    {
        return $relation instanceof PivotRelation
            && $relation->storedPivotFields() !== []
            && \count($relation->relatedTypes()) === 1;
    }

    /**
     * The related page over the relation's join, its `pivot.`-columned filters and pivot
     * field sorts applied, each member hydrated with its pivot row, which gives the pivot map
     * with no further query.
     */
    public function fetchRelatedPivotCollection(
        string $relatedType,
        object $parent,
        RelationInterface $relation,
        CollectionCriteria $criteria,
        JsonApiRequestInterface $request,
    ): PivotCollectionResult|PivotCursorCollectionResult {
        $this->assertModelParent($parent, $relation, null);
        $result = $this->withPivotMap($parent, $relation, $this->fetchRelatedCollection($relatedType, $parent, $relation, $criteria, $request));
        if ($result instanceof PivotCollectionResult || $result instanceof PivotCursorCollectionResult) {
            return $result;
        }

        return new PivotCollectionResult($result->items, [], $result->total, $result->windowed, $result->hasMore);
    }

    /**
     * Every member of `$parent`'s pivot relation with its pivot row, in one query over the join.
     */
    public function fetchRelatedPivotMap(string $parentType, string $relatedType, object $parent, RelationInterface $relation): array
    {
        $this->assertModelParent($parent, $relation, $parentType);
        $eloquentRelation = $this->pivotRelation($parent, $relation);
        if ($eloquentRelation === null) {
            return [];
        }

        \assert($relation instanceof PivotRelation);

        return $this->readPivots($eloquentRelation, $relation, \array_values($eloquentRelation->get()->all()));
    }

    /**
     * Reads every parent's pivot rows in one eager query over the relation's join, partitioned
     * by Eloquent's own eager match, as the include batch partitions them, onto copies of the
     * parents so their loaded relations stay as they are.
     */
    public function fetchRelatedPivotMapBatch(string $parentType, string $relatedType, array $parents, RelationInterface $relation): array
    {
        foreach ($parents as $parent) {
            $this->assertModelParent($parent, $relation, $parentType);
        }
        $models = $this->eloquentModels($parents);
        if ($models === [] || !$relation instanceof PivotRelation || $relation->storedPivotFields() === []) {
            return [];
        }

        $eager = $this->eagerRelation($models[0], $relation);
        if (!$eager instanceof EloquentBelongsToMany) {
            return [];
        }

        $method = $this->relationMethod($relation);
        $copies = \array_map(static fn(Model $model): Model => $model->withoutRelations(), $models);
        $copies = EagerMatch::run($eager, $copies, $method);

        $encoder = $this->encoderFor($parentType);
        $maps = [];
        foreach ($copies as $copy) {
            $members = $copy->getRelation($method);
            if ($members instanceof EloquentCollection && $members->isNotEmpty()) {
                $maps[$this->wireId($copy, $encoder)] = $this->readPivots($eager, $relation, \array_values($members->all()));
            }
        }

        return $maps;
    }

    /**
     * @deprecated use {@see supportsPivot()}; removed with {@see QueriesPivotColumnsInterface} in the next major
     */
    public function queriesPivotColumns(object $parent, RelationInterface $relation): bool
    {
        return $this->pivotRelation($parent, $relation) !== null;
    }

    /**
     * Reads each member's pivot off the `pivot` relation {@see selectPivot()} hydrated during
     * the fetch, so no query runs.
     *
     * @deprecated read the pivot map {@see fetchRelatedPivotCollection()} returns; removed with {@see QueriesPivotColumnsInterface} in the next major
     */
    public function pivotMapOf(object $parent, RelationInterface $relation, array $members): array
    {
        $eloquentRelation = $this->pivotRelation($parent, $relation);
        if ($eloquentRelation === null) {
            return [];
        }

        \assert($relation instanceof PivotRelation);

        return $this->readPivots($eloquentRelation, $relation, $members);
    }

    /**
     * The Eloquent `belongsToMany` behind a pivot relation that declares stored pivot fields,
     * or `null` for anything else (a non-pivot relation, no stored pivot fields, no such
     * relation method, a non-model parent). A relation whose pivot fields are all computed
     * reads no pivot columns, so it needs none on the pivot model.
     *
     * @return EloquentBelongsToMany<Model, Model, *, *>|null
     */
    private function pivotRelation(object $parent, RelationInterface $relation): ?EloquentBelongsToMany
    {
        if (!$parent instanceof Model || !$relation instanceof PivotRelation || $relation->storedPivotFields() === []) {
            return null;
        }

        $eloquentRelation = $this->relationQuery($parent, $relation);

        return $eloquentRelation instanceof EloquentBelongsToMany ? $eloquentRelation : null;
    }

    /**
     * `relatedId => [pivotField => value]` for the members carrying a loaded pivot, each stored
     * field read off the pivot model by its `column ?? name`. Computed fields are left to the
     * serializer, which evaluates them per member. Keyed by each member's WIRE id
     * (encoded when the related type declares an id encoder), because callers match the map
     * to linkage members by wire id.
     *
     * @param EloquentBelongsToMany<Model, Model, *, *> $eloquentRelation
     * @param list<object>                              $members
     *
     * @return array<string, array<string, mixed>>
     */
    private function readPivots(EloquentBelongsToMany $eloquentRelation, PivotRelation $relation, array $members): array
    {
        $accessor = $eloquentRelation->getPivotAccessor();
        $relatedTypes = $relation->relatedTypes();
        $encoder = \count($relatedTypes) === 1 ? $this->encoderFor($relatedTypes[0]) : null;

        $pivots = [];
        foreach ($members as $member) {
            if (!$member instanceof Model) {
                continue;
            }

            $pivot = $member->getRelation($accessor);
            if (!$pivot instanceof Model) {
                continue;
            }

            $meta = [];
            foreach ($relation->storedPivotFields() as $field) {
                $meta[$field->name()] = $this->pivotValue($pivot, $field);
            }

            $pivots[$this->wireId($member, $encoder)] = $meta;
        }

        return $pivots;
    }

    /**
     * A pivot field's value off the pivot model. A date field's column the pivot model
     * doesn't cast comes back as the stored string, so it is cast the way a `datetime`
     * cast would read it, and renders in the field's format like any other date.
     */
    private function pivotValue(Model $pivot, FieldInterface $field): mixed
    {
        $column = $field->column() ?? $field->name();
        $value = $pivot->getAttribute($column);

        if ($field instanceof DateTime && \is_string($value) && $value !== '' && !$pivot->hasCast($column)) {
            return (clone $pivot)->mergeCasts([$column => 'immutable_datetime'])->getAttribute($column);
        }

        return $value;
    }

    /**
     * Adds the join row to a related query built off `$eloquentRelation` and hydrates it onto
     * each fetched member, the way `BelongsToMany::get()` does: the pivot columns are
     * selected under a `pivot_` alias, then moved into a pivot model set as the relation's
     * pivot accessor. An after-query callback does the hydration, so every execution of the
     * builder (and of its clones) carries it.
     *
     * @param Builder<Model>                            $builder
     * @param EloquentBelongsToMany<Model, Model, *, *> $eloquentRelation
     */
    private function selectPivot(Builder $builder, EloquentBelongsToMany $eloquentRelation): void
    {
        $columns = \array_values(\array_unique(\array_filter(
            [
                $eloquentRelation->getForeignPivotKeyName(),
                $eloquentRelation->getRelatedPivotKeyName(),
                ...$eloquentRelation->getPivotColumns(),
            ],
            \is_string(...),
        )));

        foreach ($columns as $column) {
            $builder->addSelect($eloquentRelation->getTable() . '.' . $column . ' as pivot_' . $column);
        }

        $accessor = $eloquentRelation->getPivotAccessor();
        $builder->afterQuery(static function (EloquentCollection $models) use ($eloquentRelation, $accessor, $columns): void {
            foreach ($models as $model) {
                $raw = $model->getAttributes();
                $attributes = [];
                foreach ($columns as $column) {
                    $attributes[$column] = $raw['pivot_' . $column] ?? null;
                    unset($model->{'pivot_' . $column});
                }

                $model->setRelation($accessor, $eloquentRelation->newExistingPivot($attributes));
            }
        });
    }

    /**
     * The Eloquent relation method backing a JSON:API relation: its `column()` override, else
     * its name. Default: the relationship name IS the Eloquent relation method.
     */
    private function relationMethod(RelationInterface $relation): string
    {
        return $relation->column() ?? $relation->name();
    }

    /**
     * A model's JSON:API wire id — its primary key encoded through the type's id encoder
     * when one is declared, else coerced to a string (in both cases the value the type's
     * serializer `getId()` reports, and the key every relation batch / count / match map
     * is keyed by). A non-scalar key (a value object) with no encoder yields `''`.
     */
    private function wireId(Model $model, ?IdEncoderInterface $encoder = null): string
    {
        /** @var mixed $key */
        $key = $model->getKey();

        if ($encoder !== null) {
            return $encoder->encode($key);
        }

        // A key behind a value-object cast is its string form, and a uuid-like key is in lower
        // case, as the Id field renders it.
        $compared = StoredKey::comparable($key);

        return $compared === null ? '' : StoredIdForms::comparable($compared);
    }

    /**
     * The id encoder declared by `$type`'s resource, or `null` when wire == storage (no
     * resource / no Id field / no encoder — today's behaviour). The resolver is
     * injected, or resolved lazily from the container once so the hand-constructed
     * reference wiring keeps working; outside a container (a bare unit test) every type
     * resolves encoder-less.
     */
    /**
     * Each form the storage key a wire id of `$type` names may be stored in: a uuid-like key
     * in both letter cases, which a text column may keep either of, and any other key once.
     * Empty when no row can hold it.
     *
     * @return list<mixed>
     */
    private function storageKeyForms(string $type, string $id): array
    {
        $key = $this->storageKey($type, $id);

        return $key === null ? [] : StoredIdForms::forms(null, [$key]);
    }

    /**
     * The storage key a wire id of `$type` names, or null when no row can hold it: an id
     * the type's encoder can't decode, or one that isn't a UUID or ULID for a model that mints
     * them. A malformed id then reads as a missing row on every database, where PostgreSQL
     * would refuse it against a native uuid column.
     */
    private function storageKey(string $type, string $id): mixed
    {
        $encoder = $this->encoderFor($type);
        if ($encoder !== null) {
            return $encoder->decode($id);
        }

        $class = $this->modelByType[$type] ?? null;
        if ($class === null) {
            return $id;
        }
        $traits = \class_uses_recursive($class);

        $model = new $class();

        return match (true) {
            isset($traits[HasUuids::class]) => Str::isUuid($id) ? $id : null,
            isset($traits[HasUlids::class]) => Str::isUlid($id) ? $id : null,
            // An integer key is named by its canonical form only, as the persister reads it.
            \in_array($model->getKeyType(), ['int', 'integer'], true) => (string) (int) $id === $id ? $id : null,
            default => StoredKey::of($model, $model->getKeyName(), $id),
        };
    }

    /**
     * The resource serving `$type`, or `null` outside a container or for a type no resource
     * declares.
     */
    private function resourceFor(string $type): ?AbstractResource
    {
        $this->encoderFor($type);

        return $this->idEncoders?->resourceFor($type);
    }

    /**
     * Refuses to read the pivot rows of a stored pivot relation for a parent that isn't an
     * Eloquent model, naming the relation and the provider serving the parent.
     *
     * @throws PivotParentNotAModel
     */
    private function assertModelParent(object $parent, RelationInterface $relation, ?string $parentType): void
    {
        if ($parent instanceof Model || !$this->supportsPivot($relation->relatedTypes()[0] ?? '', $relation)) {
            return;
        }

        $container = Container::getInstance();
        $providers = $parentType !== null && $container->bound(DataProviderRegistry::class) ? $container->make(DataProviderRegistry::class) : null;
        $provider = $providers instanceof DataProviderRegistry && $parentType !== null && $providers->supportsType($parentType) ? $providers->forType($parentType)::class : null;

        throw PivotParentNotAModel::for($relation->name(), $parent, $parentType, $provider);
    }

    private function encoderFor(string $type): ?IdEncoderInterface
    {
        if (!$this->idEncodersResolved) {
            $container = Container::getInstance();
            $this->idEncoders = $container->bound(IdEncoderResolver::class)
                ? $container->make(IdEncoderResolver::class)
                : null;
            $this->idEncodersResolved = true;
        }

        return $this->idEncoders?->encoderFor($type);
    }

    /**
     * Pushes a criteria's filters onto a relation's correlated `withCount` COUNT subquery
     * (the {@see countRelated()} closure body), so the count reflects the SAME filtered set
     * the related endpoint would page. Extracted so the subquery Builder carries its element
     * type for the shared applier.
     *
     * @param Builder<Model>                                 $subQuery
     * @param EloquentBelongsToMany<Model, Model, *, *>|null $pivot
     */
    private function applyCountCriteria(Builder $subQuery, CollectionCriteria $criteria, ?EloquentBelongsToMany $pivot = null): void
    {
        $filterHandler = $pivot !== null ? $this->filterHandler->forPivot($pivot) : $this->filterHandler;
        $this->applier->apply($this->filtersOnly($criteria), $subQuery, $filterHandler, $this->sortHandler);
    }

    /**
     * Drops the order an Eloquent relation method's `orderBy` gives `$builder` when a
     * requested sort or the relation's own default orders it: either replaces the method's
     * order, while the related type's default follows it (ADR 0037).
     *
     * @param Builder<Model> $builder
     */
    private function replaceMethodOrder(Builder $builder, RelationInterface $relation, CollectionCriteria $criteria): void
    {
        if ($criteria->queryParameters->sort !== [] || RelationCriteriaFactory::declaresOwnOrder($relation)) {
            $builder->reorder();
        }
    }

    /**
     * The filter and sort handlers for a relation's eager query: a pivot relation's resolve a
     * `pivot.` column to its join table.
     *
     * @param EloquentRelation<Model, Model, *> $eager
     *
     * @return array{EloquentFilterHandler, EloquentSortHandler}
     */
    private function handlersFor(EloquentRelation $eager, Model $parent, RelationInterface $relation): array
    {
        if ($eager instanceof EloquentBelongsToMany && $this->pivotRelation($parent, $relation) !== null) {
            return [$this->filterHandler->forPivot($eager), $this->sortHandler->forPivot($eager)];
        }

        return [$this->filterHandler, $this->sortHandler];
    }

    /**
     * The parent-scoped Eloquent relation query for a monomorphic relation, or `null` when
     * the parent carries no such relation method (a computed/`extractUsing` view). Resolving
     * `$parent->{$method}()` adds the constraint scoping the query to this parent.
     *
     * @return EloquentRelation<Model, Model, *>|null
     */
    private function relationQuery(Model $parent, RelationInterface $relation): ?EloquentRelation
    {
        $method = $this->relationMethod($relation);
        if (!\method_exists($parent, $method)) {
            return null;
        }

        $eloquentRelation = $parent->{$method}();

        return $eloquentRelation instanceof EloquentRelation ? $eloquentRelation : null;
    }

    /**
     * A constraint-free Eloquent relation for the eager pipeline (batch / to-one match): the
     * relation resolved under {@see EloquentRelation::noConstraints()} off a fresh instance
     * of the parent's model, so the single-parent constraint is NOT applied (the eager
     * `whereIn` over the whole page replaces it — Builder::getRelation's shape). Returns
     * `null` when the parent carries no such relation method.
     *
     * @return EloquentRelation<Model, Model, *>|null
     */
    private function eagerRelation(Model $parent, RelationInterface $relation): ?EloquentRelation
    {
        $method = $this->relationMethod($relation);
        if (!\method_exists($parent, $method)) {
            return null;
        }

        $prototype = $parent->newInstance();
        $eloquentRelation = EloquentRelation::noConstraints(static fn(): mixed => $prototype->{$method}());

        return $eloquentRelation instanceof EloquentRelation ? $eloquentRelation : null;
    }

    /**
     * The subset of `$parents` that are Eloquent models (the eager pipeline / count / pivot
     * seams operate only on models; a mixed graph's non-model members are skipped).
     *
     * @param list<object> $parents
     *
     * @return list<Model>
     */
    private function eloquentModels(array $parents): array
    {
        return \array_values(\array_filter($parents, static fn(object $parent): bool => $parent instanceof Model));
    }

    /**
     * The members `$relation` computes for `$parent`, read off it (an `extractUsing()` closure
     * or a plain property) and filtered and sorted by `$criteria`.
     *
     * @return list<object>
     */
    private function computedMembers(CollectionCriteria $criteria, object $parent, RelationInterface $relation, JsonApiRequestInterface $request): array
    {
        $related = $relation->readValue($parent, $request);
        $items = match (true) {
            \is_array($related) => \array_values($related),
            $related instanceof \Traversable => \iterator_to_array($related, false),
            default => [],
        };

        /** @var list<object> $filtered */
        $filtered = $this->applier->apply($criteria, $items, $this->arrayFilterHandler, $this->arraySortHandler);

        return $filtered;
    }

    /**
     * The over-parity PHP window for a heterogeneous polymorphic to-many related endpoint:
     * read the mixed member set off the parent via the relation accessor, then filter / sort
     * / window it through core's reference in-memory handlers + the shared executor — the
     * SAME execution the in-memory witness runs, so an unknown `filter`/`sort` still `400`s
     * and the rendered page is byte-identical across the two providers.
     *
     * @return CollectionResult<object>
     */
    private function windowInPhp(
        CollectionCriteria $criteria,
        object $parent,
        RelationInterface $relation,
        JsonApiRequestInterface $request,
    ): CollectionResult {
        $filtered = $this->computedMembers($criteria, $parent, $relation, $request);

        return $this->windowExecutor->run(
            $criteria->window,
            countable: $criteria->wantsCount,
            all: static fn(): array => $filtered,
            count: static fn(): int => \count($filtered),
            page: static fn(int $offset, int $limit): array => \array_slice($filtered, $offset, $limit),
            probe: static fn(int $offset, int $limit): array => \array_slice($filtered, $offset, $limit),
        );
    }

    /**
     * The cursor (keyset) execution pushed down to SQL — the twin of the in-memory
     * witness ({@see \haddowg\JsonApi\Collection\Keyset\InMemoryKeyset}),
     * the ground truth. It resolves the keyset columns (the active
     * sort + the appended/deduped PK; validates `?sort`), applies the filters, checks
     * the cursor against the resolved columns (a stale cursor → 400), then via
     * {@see EloquentKeyset} builds the forced NULL=largest `ORDER BY` and the
     * IS-NULL-branched keyset `WHERE`, over-fetching `limit + 1` through the shared
     * {@see WindowExecutor::runCursor()}. A backward (`page[before]`) page flips every
     * direction and the after-predicate, then reverses the sliced rows to natural
     * forward order before minting.
     *
     * @param Builder<Model>                                 $builder
     * @param EloquentBelongsToMany<Model, Model, *, *>|null $pivot   the pivot relation whose join a `pivot.` keyset column reads
     *
     * @return CursorCollectionResult<object>
     */
    private function runCursor(
        Builder $builder,
        CollectionCriteria $criteria,
        CursorWindow $window,
        ?EloquentFilterHandler $filterHandler = null,
        ?EloquentSortHandler $sortHandler = null,
        ?EloquentBelongsToMany $pivot = null,
    ): CursorCollectionResult {
        $model = $builder->getModel();
        $pkColumn = $model->getKeyName();

        // Each sort reaching through relations resolves and is checked as an offset page's is,
        // and `$paths` names the relations a default order reads null through.
        [$columns, $paths] = $this->applier->keysetColumns($criteria, $this->keysetResolver->resolve(
            $criteria->queryParameters->sort,
            $criteria->sorts,
            $criteria->defaultSort,
            $pkColumn,
            request: $criteria->request,
        ));

        // Apply the FILTERS only (the keyset owns the order). A sort-stripped,
        // window-less criteria reuses the shared applier so the filter semantics are
        // identical to a plain fetch, and the empty sort adds no ORDER BY.
        $builder = $this->applier->apply($this->filtersOnly($criteria), $builder, $filterHandler ?? $this->filterHandler, $sortHandler ?? $this->sortHandler);

        // page[before] wins over page[after]: a backward page flips the directions
        // (incl. the null bucket) and the after-predicate, so "after under the
        // reversed order" is "before under the natural order".
        $backward = $window->before !== null;
        $boundary = $backward ? $window->before : $window->after;
        $orderColumns = $backward ? $this->flip($columns) : $columns;

        if ($boundary !== null) {
            $parameter = $backward ? 'page[before]' : 'page[after]';
            $this->keysetResolver->assertFresh($boundary, $columns, $parameter);
        }

        // `?withCount=_self_` counts the filtered collection, before the keyset bound.
        $counter = $criteria->wantsCount ? clone $builder : null;

        $sortHandler ??= $this->sortHandler;
        $keyset = new EloquentKeyset($model, $paths !== null ? $sortHandler->forPaths($paths) : $sortHandler, $pivot?->getTable());
        if ($boundary !== null) {
            $keyset->applyAfter($builder, $boundary, $orderColumns);
        }
        $keyset->orderBy($builder, $orderColumns);

        return $this->windowExecutor->runCursor(
            $window,
            // Over-fetch limit+1 in the (possibly flipped) order; the surplus is
            // dropped by runCursor BEFORE the cursors closure mints.
            probe: static fn(CursorWindow $w): array => \array_values((clone $builder)->limit($w->limit + 1)->get()->all()),
            cursors: function (array $rows, bool $hasMore, ?int $total) use ($window, $columns, $backward, $pivot, $keyset): CursorCollectionResult {
                // Re-orient a backward page to natural forward order for rendering.
                $page = $backward ? \array_reverse($rows) : $rows;

                return $this->mintSelected(
                    $keyset,
                    $columns,
                    \array_values($page),
                    fn(array $columns, array $page, callable $readValue): CursorCollectionResult => $this->minter->mint($window, $columns, $page, $hasMore, $readValue, $total),
                    static fn(object $row, string $column): string|int|float|bool|null => CursorTokenMinter::coerce(self::keysetValue($row, $column, $pivot)),
                );
            },
            count: $counter === null ? null : static fn(): int => $counter->reorder()->count(),
        );
    }

    public function keysCursorSort(string $type, SortInterface $sort): bool
    {
        return $this->sortHandler->keysCursorSort($sort);
    }

    /**
     * Mints a cursor page through `$mint`, reading each custom level whose value
     * `$keyset` selected off the row rather than through the sort's `keysetValue()`, then
     * drops the selected values from the models.
     *
     * @param list<KeysetColumn>                                                                                  $columns
     * @param list<object>                                                                                        $page
     * @param callable(list<KeysetColumn>, list<object>, callable(object, string): (scalar|null)): CursorCollectionResult<object> $mint
     * @param callable(object, string): (scalar|null)                                                             $readValue
     *
     * @return CursorCollectionResult<object>
     */
    private function mintSelected(EloquentKeyset $keyset, array $columns, array $page, callable $mint, callable $readValue): CursorCollectionResult
    {
        $selected = $keyset->selectedValues();
        if ($selected === []) {
            return $mint($columns, $page, $readValue);
        }

        $result = $mint(
            \array_map(static fn(KeysetColumn $c): KeysetColumn => isset($selected[$c->column]) ? new KeysetColumn($c->column, $c->descending) : $c, $columns),
            $page,
            static fn(object $row, string $column): string|int|float|bool|null => isset($selected[$column]) && $row instanceof Model
                ? CursorTokenMinter::coerce($keyset->readSelected($row, $column))
                : $readValue($row, $column),
        );

        foreach ($page as $row) {
            if ($row instanceof Model) {
                foreach ($selected as $alias) {
                    $row->offsetUnset($alias);
                }
            }
        }

        return $result;
    }

    /**
     * A fetched row's value of a keyset column, a `pivot.` column read off the join row
     * `$pivot` hydrated onto it.
     *
     * @param EloquentBelongsToMany<Model, Model, *, *>|null $pivot
     */
    private static function keysetValue(object $row, string $column, ?EloquentBelongsToMany $pivot): mixed
    {
        if (!$row instanceof Model) {
            return null;
        }

        if ($pivot !== null && \str_starts_with($column, RelationCriteriaFactory::PIVOT_PREFIX)) {
            $join = $row->getRelation($pivot->getPivotAccessor());

            return $join instanceof Model ? $join->getAttribute(\substr($column, \strlen(RelationCriteriaFactory::PIVOT_PREFIX))) : null;
        }

        return $row->getAttribute($column);
    }

    /**
     * A sort-stripped, window-less copy of `$criteria` so the shared applier applies
     * only its FILTERS on the cursor path (the keyset owns the order).
     */
    private function filtersOnly(CollectionCriteria $criteria): CollectionCriteria
    {
        return new CollectionCriteria(
            new QueryParameters(
                $criteria->queryParameters->fields,
                $criteria->queryParameters->includes,
                sort: [],
                filter: $criteria->queryParameters->filter,
                pagination: $criteria->queryParameters->pagination,
            ),
            $criteria->filters,
            sorts: [],
            window: null,
            defaultSort: [],
            aliasOf: $criteria->aliasOf,
            request: $criteria->request,
            paths: $criteria->paths,
        );
    }

    /**
     * The keyset columns with every direction flipped — the backward-page order
     * (which, under NULL=largest, also flips the null-bucket placement).
     *
     * @param list<KeysetColumn> $columns
     *
     * @return list<KeysetColumn>
     */
    private function flip(array $columns): array
    {
        return \array_map(
            static fn(KeysetColumn $column): KeysetColumn => $column->flipped(),
            $columns,
        );
    }

    /**
     * A fresh root query for the type's model.
     *
     * @return Builder<Model>
     */
    private function newQuery(string $type): Builder
    {
        $class = $this->modelByType[$type]
            ?? throw new \LogicException(\sprintf('No Eloquent model is mapped for JSON:API type "%s".', $type));

        $model = new $class();
        \assert($model instanceof Model);

        return $model->newQuery();
    }

    /**
     * A fresh root query for the type's model with the soft-delete global scope lifted, so a
     * trashed row is visible (the restore/force-delete target resolution). This is exactly what
     * Eloquent's `withTrashed()` macro does; the real Builder method is used directly (the macro
     * is invisible to static analysis), and on a non-soft-deletable model the scope is absent,
     * so this is a harmless no-op.
     *
     * @return Builder<Model>
     */
    private function newQueryWithTrashed(string $type): Builder
    {
        return $this->newQuery($type)->withoutGlobalScope(SoftDeletingScope::class);
    }
}
