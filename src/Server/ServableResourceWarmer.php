<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Server;

use haddowg\JsonApi\Collection\LinkRows\LinkRowQuery;
use haddowg\JsonApi\Collection\LinkRows\LinkRowQueryInterface;
use haddowg\JsonApi\OpenApi\Metadata\ActionDeclarations;
use haddowg\JsonApi\OpenApi\ProjectedTypes;
use haddowg\JsonApi\OpenApi\RelatedTypeNotRegistered;
use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Pagination\MultiPaginator;
use haddowg\JsonApi\Pagination\PaginatorInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\DocumentMetaMisdeclared;
use haddowg\JsonApi\Resource\Field\DefaultSortedRelationInterface;
use haddowg\JsonApi\Resource\Field\FieldInterface;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\MorphTo;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Field\StoresIdentifiersInterface;
use haddowg\JsonApi\Resource\Filter\FilterInterface;
use haddowg\JsonApi\Resource\Filter\WhereColumn;
use haddowg\JsonApi\Resource\Filter\WhereGroup;
use haddowg\JsonApi\Resource\Sort\KeysetSortInterface;
use haddowg\JsonApi\Resource\Sort\QueryKeysetSortInterface;
use haddowg\JsonApi\Resource\Sort\RelationSorts;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApi\Resource\Sort\SortDirective;
use haddowg\JsonApi\Resource\Sort\SortFamilyInterface;
use haddowg\JsonApi\Resource\Sort\SortInterface;
use haddowg\JsonApi\Resource\Through\ReachesThrough;
use haddowg\JsonApi\Serializer\RelationFilterDefaultsValidator;
use haddowg\JsonApi\Serializer\RelationOrderValidator;
use haddowg\JsonApiLaravel\Action\ActionRegistry;
use haddowg\JsonApiLaravel\Action\ActionScope;
use haddowg\JsonApiLaravel\Authorization\Authorizer;
use haddowg\JsonApiLaravel\DataPersister\DataPersisterRegistry;
use haddowg\JsonApiLaravel\DataProvider\DataProviderRegistry;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\AlternateKeys;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\AppliesToEloquentQueryBuilder;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentFilterHandler;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\OrdersEloquentQueryBuilder;
use haddowg\JsonApiLaravel\DataProvider\InverseRelations;
use haddowg\JsonApiLaravel\DataProvider\KeysCursorSortsInterface;
use haddowg\JsonApiLaravel\DataProvider\PivotRowRelationRouter;
use haddowg\JsonApiLaravel\DataProvider\Polymorphism;
use haddowg\JsonApiLaravel\Discovery\Discovery;
use haddowg\JsonApiLaravel\OpenApi\Metadata\MetadataSource;
use haddowg\JsonApiLaravel\Operation\DocumentMetaResolver;
use haddowg\JsonApiLaravel\Operation\Operation;
use haddowg\JsonApiLaravel\Operation\RequestMetaResolver;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Psr\Log\LoggerInterface;

/**
 * Asserts at `artisan optimize` (a deploy step) that every registered type is actually
 * **servable** — that the capabilities its exposed routes require are present — so a
 * configuration mistake fails the BUILD instead of a runtime 500 (or, worse, a silently
 * malformed response) on the first request.
 *
 * Unlike the {@see \haddowg\JsonApiLaravel\OpenApi\DocumentWarmer} (optional, non-fatal),
 * this warmer is **mandatory**: {@see warm()} collects every problem and the
 * `jsonapi:optimize` command turns a non-empty result into a command FAILURE, so a bad
 * config fails the deploy step. It checks, per `(server, type)`:
 *
 *  - **A read operation needs a {@see DataProviderInterface}.** Collection/single fetch
 *    (and update/delete, which load-then-mutate) cannot run without a provider that
 *    supports the type.
 *  - **A write operation needs a {@see DataPersisterInterface}.** Declaring a hydrator is
 *    necessary but not sufficient — the persister commits it.
 *  - **An `AbstractResource` must declare exactly one {@see Id} field.** A missing Id
 *    otherwise serializes every object of the type with `id: ""` on every response, with
 *    no boot-time signal.
 *  - **A polymorphic relation's candidate serializers must discriminate by class.** A
 *    candidate that does not override {@see AbstractResource::getType()} returns
 *    `static::$type` unconditionally and so silently claims (and mis-serializes) members
 *    of its siblings' types — this is also the morph-map safety net (a mis-registered
 *    morph alias surfaces here).
 *  - **(Eloquent-backed types) every relation read off the model names a real model
 *    method.** The relation method is the runtime's `column() ?? name()` (a `storedAs()`
 *    alias redirects it), and a relation carrying an `extractUsing()`/`serializeUsing()`
 *    closure never touches a model method at all — so only a relation whose read path
 *    actually needs the method is checked. A typo'd relation name would otherwise 500 (or
 *    return an empty relation) at runtime; this catches it at deploy. Gated on the type
 *    resolving to an {@see EloquentDataProvider} model, so a POPO / in-memory type is not
 *    false-flagged.
 *  - **(Eloquent-backed types) every sortable field / column-backed filter resolves to a
 *    real table column.** A `->sortable()` field (or a column-backed filter) whose column
 *    was renamed in a migration would otherwise pass `php artisan optimize` cleanly and
 *    then `QueryException`-500 on the first `?sort=`/`?filter=` request.
 *    Columns are resolved against the model's table (accepting cast keys); a qualified
 *    (dotted) path targets another table and is not validated. Skipped when schema
 *    introspection is unavailable (no migrated DB at build time — a different concern that
 *    must not fail the deploy).
 *  - **A relation's related endpoint must point at a type the server registers.**
 *    `GET /{type}/{id}/{rel}` returns the related type as primary data, so a server that
 *    does not register it has neither a serializer to render the response nor a field
 *    inventory to describe it. Core's {@see ProjectedTypes::relatedOnly()} reports that
 *    set and the OpenAPI projector refuses to build a document while it is non-empty;
 *    this reports the same fault at `artisan optimize`, in core's own wording, naming the
 *    configured server rather than its document title.
 *  - **A resource's action links must name an action it has.** An
 *    {@see \haddowg\JsonApi\Resource\Link\ActionLink} in `links()` links a resource-scope
 *    custom action of the type. A server without it leaves the link out, but a path no
 *    server serving the type has would never render, so it is reported, naming the
 *    resource class. Building the
 *    links also throws core's own declaration errors: two action links for one path, or a
 *    declared link named like an action link.
 *
 *  - **A collection action may list only filters its mount type declares.** Core's
 *    action-declaration check, run with the type's filter keys.
 *  - **An identified `MorphToMany` read through an `identifiedBy()` closure is logged.**
 *    Core's in-memory notice says why its link rows are served in memory, as a notice
 *    rather than a problem, since the build is still servable.
 *  - **A to-many's read order must name sorts the relation accepts.** Core's
 *    {@see RelationOrderValidator}, run per resource.
 *  - **A relation's `withoutFilterDefaults()` must name defaulted filters.** Core's
 *    {@see RelationFilterDefaultsValidator}, run per resource.
 *  - **A relation must reach its rows.** A foreign key holds the parent's id and its related
 *    type's provider and persister use it, and a to-many of a parent no model serves into a
 *    type with global scopes declares a foreign key or `extractUsing()` ({@see ForeignKeyGuard}).
 *  - **An inverse relation must have link rows to read.** One declared with `inverseOf()` names
 *    a relation with declared link-row fields on the same server, Eloquent can join its owners,
 *    and it declares a read rule of its own when that relation has one
 *    ({@see InverseRelationGuard}). A type that fails this is checked no further.
 *  - **A filter's traversal path must resolve.** A `WhereThrough` or `WhereThroughIn`
 *    path ending on a polymorphic relation has no single id to compare
 *    ({@see FilterPathGuard}), a relation's scoped filters included.
 *  - **A path through relations must run.** A sort declared with `->through()` must
 *    resolve, and on a type an Eloquent model serves, a filter's or sort's path must be one
 *    the Eloquent provider can walk ({@see ThroughPathGuard}).
 *  - **A cursor page's sorts must key it.** A collection that may page by cursor, the
 *    type's own or a to-many's related collection, orders the page by keyset, which takes
 *    a {@see SortByField}, a {@see KeysetSortInterface} or a {@see QueryKeysetSortInterface},
 *    and on a provider that implements {@see KeysCursorSortsInterface} one it can order by.
 *    A sort family resolves its sorts per request, so it is checked then.
 *  - **Eloquent-only filters and sorts are warned about elsewhere.** A type served by a
 *    provider other than the Eloquent one that declares an
 *    {@see AppliesToEloquentQueryBuilder} filter or an {@see OrdersEloquentQueryBuilder} sort
 *    logs a warning naming the filter or sort and the type: no other provider applies them,
 *    so a request using one is a `500`. An identified `MorphToMany`'s are checked against
 *    what reads its link rows. It is a warning rather than a problem because a custom
 *    provider may apply them itself.
 *  - **A column comparison compares columns of the model.** A {@see WhereColumn} on a type
 *    an Eloquent model serves names columns of its table: both, or with a path only the
 *    first, since the second is checked on the model the path reaches.
 *  - **A type's declared meta must read.** Every request, resource object, relationship
 *    write and `202` meta it, its relations and its actions' handlers declare is read, so a
 *    member declared twice or two `additionalProperties` entries are reported, as is a
 *    `getMeta()` override beside `resourceMeta()` and request meta on a raw-body action.
 *
 * Standalone-serializer types are validated too — a
 * fetch-opened standalone type without a provider is exactly the deploy-time
 * misconfiguration this warmer exists to catch. Gating is on the per-type operation
 * allow-list, so an embedded-only standalone serializer (no operations) and a
 * relationship-only target (served through its parent's provider) are not false-flagged.
 */
final class ServableResourceWarmer
{
    /**
     * @param list<string> $serverNames the declared server names (including `default`)
     */
    public function __construct(
        private readonly ServerRegistry $servers,
        private readonly Discovery $discovery,
        private readonly DataProviderRegistry $providers,
        private readonly DataPersisterRegistry $persisters,
        private readonly TypeMetadataResolver $types,
        private readonly MetadataSource $metadata,
        private readonly array $serverNames,
        private readonly ?ActionRegistry $actions = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?Authorizer $authorizer = null,
    ) {}

    /**
     * The types per server that no request renders, filled on first use.
     *
     * @var array<string, list<string>>
     */
    private array $unrendered = [];

    /**
     * Validates every registered type across every server, returning the list of
     * servability problems (empty when the whole surface is servable). The
     * `jsonapi:optimize` command fails the deploy when this is non-empty.
     *
     * @return list<string>
     */
    public function warm(): array
    {
        $problems = [];

        foreach ($this->serverNames as $serverName) {
            foreach ($this->discovery->resourcesFor($serverName) as $descriptor) {
                $type = $descriptor->type;
                if ($type === '') {
                    continue;
                }

                // The checks below read the rows an inverse relation is bound to.
                if (!$this->guardInverseRelations($serverName, $type, $problems)) {
                    continue;
                }
                $this->guardServability($type, $descriptor->operations, $problems);
                $this->guardExactlyOneId($serverName, $type, $problems);
                $this->guardPolymorphicDiscrimination($serverName, $type, $problems);
                $this->guardEloquentRelationMethods($serverName, $type, $problems);
                $this->guardSortableFilterableColumns($serverName, $type, $problems);
                $this->guardActionLinks($serverName, $type, $problems);
                $this->guardRelationOrder($serverName, $type, $problems);
                $this->guardQueriedPaging($serverName, $type, $problems);
                $this->guardRelationFilterDefaults($serverName, $type, $problems);
                $this->guardForeignKeys($serverName, $type, $descriptor->exposes(Operation::Update), $problems);
                $this->guardFilterPaths($serverName, $type, $problems);
                $this->guardThroughPaths($serverName, $type, $problems);
                $this->guardDocumentMeta($serverName, $type, $problems);
                $this->guardTypedMeta($serverName, $type, $problems);
                $this->guardCursorSorts($serverName, $type, $problems);
                $this->noteInMemoryLinkRows($serverName, $type);
                $this->warnEloquentOnlyCriteria($serverName, $type);
                $this->warnAboutIds($serverName, $type);
            }

            // The standalone-serializer types run the
            // same guards: servability bites (a fetch-opened standalone type needs a
            // provider), while the resource-shaped guards no-op — a resource-less type has
            // no field inventory, so resourceFor() is null and relationsFor() is empty.
            foreach ($this->discovery->serializersFor($serverName) as $descriptor) {
                $type = $descriptor->type;
                if ($type === '') {
                    continue;
                }

                $this->guardServability($type, $descriptor->operations, $problems);
                $this->guardExactlyOneId($serverName, $type, $problems);
                $this->guardPolymorphicDiscrimination($serverName, $type, $problems);
                $this->guardEloquentRelationMethods($serverName, $type, $problems);
                $this->guardSortableFilterableColumns($serverName, $type, $problems);
                $this->guardDocumentMeta($serverName, $type, $problems);
                $this->guardTypedMeta($serverName, $type, $problems);
            }

            $this->guardRelatedEndpointTargets($serverName, $problems);
            $this->guardActionFilters($serverName, $problems);
        }

        return $problems;
    }

    /**
     * Reports every relation on `$serverName` that exposes its related endpoint to a type
     * the server does not register — the fault core's OpenAPI projector refuses to build a
     * document over.
     *
     * {@see ProjectedTypes::relatedOnly()} is the rule and the only thing consulted to
     * decide whether there is a fault. The walk below runs only once that has reported
     * something, purely to attribute each offending type back to the relation that exposed
     * it; the wording is core's own {@see RelatedTypeNotRegistered} message, so the
     * build-time report and the export-time throw read identically.
     *
     * @param list<string> $problems
     */
    private function guardRelatedEndpointTargets(string $serverName, array &$problems): void
    {
        $metadata = $this->metadata->forServer($serverName);
        $offending = ProjectedTypes::relatedOnly($metadata);
        if ($offending === []) {
            return;
        }

        foreach ($metadata->types() as $type) {
            foreach ($type->relations() as $relation) {
                if (!$relation->exposesRelatedEndpoint()) {
                    continue;
                }

                foreach ($relation->relatedTypes() as $relatedType) {
                    if (\in_array($relatedType, $offending, true)) {
                        $problems[] = (new RelatedTypeNotRegistered(
                            $serverName,
                            $type->type(),
                            $relation->name(),
                            $relatedType,
                        ))->getMessage();
                    }
                }
            }
        }
    }

    /**
     * Reports a collection action listing a filter its mount type does not declare, in the
     * words core's OpenAPI projection would refuse the document with. Route registration
     * makes the same check, but a cached route table skips it.
     *
     * @param list<string> $problems
     */
    private function guardActionFilters(string $serverName, array &$problems): void
    {
        foreach ($this->metadata->forServer($serverName)->types() as $type) {
            try {
                ActionDeclarations::validateType($type);
            } catch (\LogicException $e) {
                if (!\in_array($e->getMessage(), $problems, true)) {
                    $problems[] = $e->getMessage();
                }
            }
        }
    }

    /**
     * @param list<string> $operations the type's exposed CRUD operation allow-list
     * @param list<string> $problems
     */
    private function guardServability(string $type, array $operations, array &$problems): void
    {
        $needsProvider = \array_intersect(
            [Operation::FetchCollection->value, Operation::FetchOne->value, Operation::Update->value, Operation::Delete->value],
            $operations,
        ) !== [];
        if ($needsProvider && !$this->providers->supportsType($type)) {
            $problems[] = \sprintf(
                'The JSON:API type "%s" exposes a read operation but no DataProvider supports it. '
                . 'Register a DataProviderInterface for it (e.g. the Eloquent provider\'s model map), '
                . 'or remove its read operations from the allow-list.',
                $type,
            );
        }

        $needsPersister = \array_intersect(
            [Operation::Create->value, Operation::Update->value, Operation::Delete->value],
            $operations,
        ) !== [];
        if ($needsPersister && !$this->persisters->supportsType($type)) {
            $problems[] = \sprintf(
                'The JSON:API type "%s" exposes a write operation but no DataPersister supports it. '
                . 'Register a DataPersisterInterface for it, or remove its write operations from the allow-list.',
                $type,
            );
        }
    }

    /**
     * Builds the resource's links, so a duplicate or clashing declaration throws, and reports
     * each declared action link whose path no server serving `$type` has a resource-scope
     * action for. A server without the action leaves the link out, so only that fails.
     *
     * @param list<string> $problems
     */
    private function guardActionLinks(string $serverName, string $type, array &$problems): void
    {
        $resource = $this->types->resourceFor($this->servers->get($serverName), $type);
        if (!$resource instanceof AbstractResource) {
            return;
        }

        // A duplicate or clashing declaration throws core's \LogicException, naming the
        // resource class, as the OpenAPI metadata would when it reads the same links.
        $resource->allLinks();
        foreach ($resource->allActionLinks() as $link) {
            foreach ($this->serverNames as $candidate) {
                if ($this->servesType($candidate, $type)
                    && $this->actions?->descriptorFor($candidate, $type, ActionScope::Resource, $link->path) !== null) {
                    continue 2;
                }
            }

            $problem = \sprintf(
                'The JSON:API resource %s declares an action link for "%s", but no server serving type "%s" has a '
                . 'resource-scope action with that path. Declare #[AsJsonApiAction(type: \'%s\', path: \'%s\')], '
                . 'or remove the action link.',
                $resource::class,
                $link->path,
                $type,
                $type,
                $link->path,
            );
            // Reported once, though every server serving the type reaches it.
            if (!\in_array($problem, $problems, true)) {
                $problems[] = $problem;
            }
        }
    }

    private function servesType(string $serverName, string $type): bool
    {
        foreach ($this->discovery->resourcesFor($serverName) as $descriptor) {
            if ($descriptor->type === $type) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reports a relation declared with `inverseOf()` that can't be read, or that shows what its
     * forward relation restricts without saying so ({@see InverseRelationGuard}), and says
     * whether there was none. Route registration makes the same check, but a cached route table
     * skips it.
     *
     * @param list<string> $problems
     */
    private function guardInverseRelations(string $serverName, string $type, array &$problems): bool
    {
        $server = $this->servers->get($serverName);
        $resource = $this->types->resourceFor($server, $type);
        if ($resource === null) {
            return true;
        }

        try {
            (new InverseRelationGuard(
                fn(): DataProviderRegistry => $this->providers,
                fn(): DataPersisterRegistry => $this->persisters,
                fn(): Authorizer => $this->authorizer ?? Container::getInstance()->make(Authorizer::class),
            ))->check($server, $serverName, $type, $resource);
        } catch (\LogicException $e) {
            $problems[] = $e->getMessage();

            return false;
        }

        return true;
    }

    /**
     * Reports a to-many whose read order names a sort the relation doesn't accept, in core's
     * {@see RelationOrderValidator} wording, or a pivot field its related type's provider can't
     * query ({@see RelationOrderGuard}). Route registration makes the same check, but a cached
     * route table skips it.
     *
     * @param list<string> $problems
     */
    private function guardRelationOrder(string $serverName, string $type, array &$problems): void
    {
        $server = $this->servers->get($serverName);
        $resource = $this->types->resourceFor($server, $type);
        if ($resource === null) {
            return;
        }

        try {
            (new RelationOrderGuard(fn(): DataProviderRegistry => $this->providers))->check($server, $type, $resource);
        } catch (\LogicException $e) {
            $problems[] = $e->getMessage();
        }
    }

    /**
     * Reports a pivot side `through()` names that its Eloquent relation doesn't key
     * ({@see PivotSideGuard}), stored pivot fields no provider reads ({@see PivotStorageGuard}),
     * and a relation that can't reach its rows ({@see ForeignKeyGuard}): a foreign key that
     * holds no parent id or that its related type's provider or persister can't use, or a
     * to-many of a parent no model serves into a type whose global scopes it would bypass.
     * Route registration makes the same check, but a cached route table skips it.
     *
     * Such a to-many is passed when no request reads it. A write-only relation renders
     * nowhere, and with no Update on its type only a create sets it, which reads no current
     * members. A type no request renders has no reads of any relation.
     *
     * @param list<string> $problems
     */
    private function guardForeignKeys(string $serverName, string $type, bool $updatable, array &$problems): void
    {
        $server = $this->servers->get($serverName);
        $resource = $this->types->resourceFor($server, $type);
        if ($resource === null) {
            return;
        }

        try {
            (new PivotSideGuard(fn(): DataProviderRegistry => $this->providers))->check($type, $resource);
        } catch (\LogicException $e) {
            $problems[] = $e->getMessage();
        }

        try {
            (new PivotStorageGuard(fn(): DataProviderRegistry => $this->providers))->check($type, $resource);
        } catch (\LogicException $e) {
            $problems[] = $e->getMessage();
        }

        try {
            $unrendered = \in_array($type, $this->unrendered[$serverName] ??= $this->unrenderedTypes($serverName), true);
            (new ForeignKeyGuard(fn(): DataProviderRegistry => $this->providers, fn(): DataPersisterRegistry => $this->persisters))->check(
                $server,
                $type,
                $resource,
                unread: static fn(RelationInterface $relation): bool => $unrendered || (!$updatable && $relation->isWriteOnly()),
            );
        } catch (\LogicException $e) {
            $problems[] = $e->getMessage();
        }
    }

    /**
     * The `relatedOnly` types of `$serverName` that no relation targets and no action
     * answers with. Such a type serves no endpoint, is never related or included, and
     * appears in no response, so it is only ever hydrated, as an action's input.
     *
     * @return list<string>
     */
    private function unrenderedTypes(string $serverName): array
    {
        if ($this->actions === null) {
            return [];
        }

        $server = $this->servers->get($serverName);
        $reached = [];
        foreach ([...$this->discovery->resourcesFor($serverName), ...$this->discovery->serializersFor($serverName)] as $descriptor) {
            if ($descriptor->type === '') {
                continue;
            }

            foreach ($this->types->resourceFor($server, $descriptor->type)?->allFields() ?? [] as $relation) {
                if ($relation instanceof RelationInterface) {
                    foreach ($relation->relatedTypes() as $relatedType) {
                        $reached[$relatedType] = true;
                    }
                }
            }
        }

        foreach ($this->actions->forServer($serverName) as $action) {
            $reached[$action->outputType] = true;
            foreach ($action->responds as $response) {
                if ($response['ref'] !== null) {
                    $reached[$response['ref']] = true;
                }
            }
        }

        $unrendered = [];
        foreach ($this->discovery->resourcesFor($serverName) as $descriptor) {
            if ($descriptor->type !== '' && $descriptor->relatedOnly && !isset($reached[$descriptor->type])) {
                $unrendered[] = $descriptor->type;
            }
        }

        return $unrendered;
    }

    /**
     * Reports a misdeclared top-level document meta on the type, or on an action handler
     * mounted on it, in core's {@see DocumentMetaMisdeclared} wording. Route registration
     * makes the same check, but a cached route table skips it.
     *
     * @param list<string> $problems
     */
    private function guardDocumentMeta(string $serverName, string $type, array &$problems): void
    {
        $server = $this->servers->get($serverName);

        try {
            $declarer = $this->types->resourceFor($server, $type)
                ?? ($server->hasSerializerFor($type) ? $server->serializerFor($type) : null);
            if ($declarer !== null) {
                DocumentMetaResolver::assertDeclared($declarer, $type, DocumentMetaResolver::deleteResponses($this->discovery, $serverName, $type));
            }
            $actions = $this->actions;
            if ($actions !== null) {
                foreach ($actions->forServer($serverName) as $action) {
                    if ($action->type === $type) {
                        $actions->declaredResponsesFor($action);
                    }
                }
            }
        } catch (DocumentMetaMisdeclared $e) {
            $problems[] = $e->getMessage();
        }
    }

    /**
     * Reports a misdeclared request, resource object, relationship write or `202` meta on the
     * type, its relations or an action handler mounted on it, standalone or inside an Atomic
     * Operations batch, in core's {@see \haddowg\JsonApi\Resource\MetaMisdeclared}
     * wording; a resource overriding the deprecated `getMeta()` beside its `resourceMeta()`;
     * and an action taking a raw body that declares request meta. Route registration makes
     * the same check, but a cached route table skips it.
     *
     * @param list<string> $problems
     */
    private function guardTypedMeta(string $serverName, string $type, array &$problems): void
    {
        $server = $this->servers->get($serverName);

        try {
            $resource = $this->types->resourceFor($server, $type);
            RequestMetaResolver::assertDeclared(
                $resource ?? ($server->hasHydratorFor($type) ? $server->hydratorFor($type) : null),
                $resource ?? ($server->hasSerializerFor($type) ? $server->serializerFor($type) : null),
                $type,
                RequestMetaResolver::relationsOf($resource),
            );
            foreach ($this->actions === null ? [] : $this->actions->forServer($serverName) as $action) {
                $handler = $action->type === $type ? $this->actions?->requestMetaFor($action) : null;
                if ($handler !== null) {
                    RequestMetaResolver::assertActionDeclared($handler, $action);
                }
            }
        } catch (\LogicException $e) {
            $problems[] = $e->getMessage();
        }
    }

    /**
     * Reports a relation whose `withoutFilterDefaults()` names a key no related type defaults,
     * or drops a default its filter can't drop, in core's {@see RelationFilterDefaultsValidator}
     * wording. Route registration makes the same check, but a cached route table skips it.
     *
     * @param list<string> $problems
     */
    private function guardRelationFilterDefaults(string $serverName, string $type, array &$problems): void
    {
        $server = $this->servers->get($serverName);
        $resource = $this->types->resourceFor($server, $type);
        if ($resource === null) {
            return;
        }

        try {
            (new RelationFilterDefaultsValidator($server))->validate($type, $resource);
        } catch (\LogicException $e) {
            $problems[] = $e->getMessage();
        }
    }

    /**
     * Reports a declared filter whose traversal path can't be resolved, such as one ending on
     * a polymorphic relation ({@see FilterPathGuard}). Route registration makes the same
     * check, but a cached route table skips it.
     *
     * @param list<string> $problems
     */
    private function guardFilterPaths(string $serverName, string $type, array &$problems): void
    {
        $server = $this->servers->get($serverName);
        $resource = $this->types->resourceFor($server, $type);
        if ($resource === null) {
            return;
        }

        try {
            FilterPathGuard::check($server, $resource, servedBy: fn(string $served): string|false|null => $this->providers->supportsType($served) ? ($this->eloquentModelClassFor($served) ?? false) : null, pivotRows: new PivotRowRelationRouter($this->providers));
        } catch (\LogicException $e) {
            $problems[] = $e->getMessage();
        }
    }

    /**
     * Reports a filter or sort declared with `->through()` that can't run: a sort whose path
     * can't be resolved, and on a type an Eloquent model serves, a path the Eloquent provider
     * can't walk ({@see ThroughPathGuard}).
     *
     * @param list<string> $problems
     */
    private function guardThroughPaths(string $serverName, string $type, array &$problems): void
    {
        $server = $this->servers->get($serverName);
        $resource = $this->types->resourceFor($server, $type);
        if ($resource === null) {
            return;
        }

        foreach ((new ThroughPathGuard($this->providers))->check($server, $serverName, $resource) as $problem) {
            $problems[] = $problem;
        }
    }

    /**
     * Reports a sort that a cursor page of `$type`'s collection, or of one of its to-many's
     * related collections, can't be ordered by.
     *
     * @param list<string> $problems
     */
    private function guardCursorSorts(string $serverName, string $type, array &$problems): void
    {
        $server = $this->servers->get($serverName);
        $resource = $this->types->resourceFor($server, $type);
        if ($resource === null) {
            return;
        }

        $default = $server->defaultPaginator();
        if (self::pagesByCursor($resource->pagination($default))) {
            $this->guardKeyable($type, $resource->allSorts(), \sprintf('The collection of type "%s" on server "%s"', $type, $serverName), $problems);
        }

        foreach ($this->types->relationsFor($server, $type) as $relation) {
            // A queried relation that pages by cursor is refused by guardQueriedPaging().
            if (!$relation->isToMany() || ($relation instanceof MorphToMany && $relation->isQueried())) {
                continue;
            }

            $relatedTypes = $relation->relatedTypes();
            $related = \count($relatedTypes) === 1 ? $this->types->resourceFor($server, $relatedTypes[0]) : null;
            if (!self::pagesByCursor($relation->pagination($related?->pagination($default) ?? $default))) {
                continue;
            }

            $this->guardKeyable(
                $relatedTypes[0] ?? $type,
                RelationSorts::vocabulary($relation, $server),
                \sprintf('The related collection of relation "%s" on type "%s" on server "%s"', $relation->name(), $type, $serverName),
                $problems,
            );
        }
    }

    /**
     * @param list<SortInterface> $sorts
     * @param list<string>        $problems
     */
    private function guardKeyable(string $type, array $sorts, string $collection, array &$problems): void
    {
        $provider = $this->providers->supportsType($type) ? $this->providers->forType($type) : null;
        foreach ($sorts as $sort) {
            if ($sort instanceof SortFamilyInterface || $sort instanceof SortByField) {
                continue;
            }

            if (!$sort instanceof KeysetSortInterface && !$sort instanceof QueryKeysetSortInterface) {
                $problems[] = \sprintf(
                    '%s pages by cursor, but its sort "%s" (%s) implements neither %s nor %s, so a cursor page cannot be ordered by it. Implement one on the sort, or page the collection by number or offset.',
                    $collection,
                    $sort->key(),
                    $sort::class,
                    KeysetSortInterface::class,
                    QueryKeysetSortInterface::class,
                );

                continue;
            }

            if ($provider instanceof KeysCursorSortsInterface && !$provider->keysCursorSort($type, $sort)) {
                $problems[] = \sprintf(
                    '%s pages by cursor, but %s cannot order a cursor page by its sort "%s" (%s). On the Eloquent provider the sort\'s arm must implement EloquentKeysetSortArmInterface.',
                    $collection,
                    $provider::class,
                    $sort->key(),
                    $sort::class,
                );
            }
        }
    }

    /**
     * Logs a warning for each Eloquent-only filter or sort `$type` declares, its relations'
     * included, when what runs it is not the Eloquent provider: an
     * {@see AppliesToEloquentQueryBuilder} filter, at any depth of a group, and an
     * {@see OrdersEloquentQueryBuilder} sort. Another provider raises a `500` for them unless
     * it applies them itself.
     *
     * A relation's run on its related type's provider. An identified `MorphToMany`'s run on
     * its link rows instead, whatever its related types: on `$type`'s provider when the
     * relation declares the rows' fields, else in memory, and a `queriedBy()` closure applies
     * its own. Any other relation to several types takes no query, so it runs none.
     */
    private function warnEloquentOnlyCriteria(string $serverName, string $type): void
    {
        if ($this->logger === null) {
            return;
        }

        $server = $this->servers->get($serverName);
        $resource = $this->types->resourceFor($server, $type);
        if ($resource === null) {
            return;
        }

        $sortsOf = static fn(SortDirective $directive): SortInterface => $directive->sort;
        $declared = [[$type, null, [...$resource->allFilters(), ...$resource->allSorts(), ...\array_map($sortsOf, $resource->defaultSort())]]];
        foreach ($this->types->relationsFor($server, $type) as $relation) {
            if ($relation instanceof MorphToMany && ($relation->storesIdentifiers() || $relation->isQueried())) {
                if (!$relation->isQueried()) {
                    $this->warnEloquentOnlyLinkRowCriteria($serverName, $type, $relation);
                }

                continue;
            }
            if (\count($relation->relatedTypes()) === 1) {
                $defaults = $relation instanceof DefaultSortedRelationInterface ? $relation->defaultSort() : [];
                $declared[] = [$relation->relatedTypes()[0], $relation, [...$relation->allFilters(), ...$relation->sorts(), ...\array_map($sortsOf, $defaults)]];
            }
        }

        foreach ($declared as [$runsOn, $relation, $items]) {
            $provider = $this->providers->supportsType($runsOn) ? $this->providers->forType($runsOn) : null;
            if ($provider === null || $provider instanceof EloquentDataProvider) {
                continue;
            }

            foreach (self::eloquentOnly($items) as $item) {
                $this->logger->warning(\sprintf(
                    'The %s "%s" (%s) of %s runs only on the Eloquent provider, but type "%s" is served by %s, so a request using it is a 500 unless that provider applies it itself.',
                    $item instanceof SortInterface ? 'sort' : 'filter',
                    $item->key(),
                    $item::class,
                    $relation !== null ? \sprintf('relation "%s" on type "%s"', $relation->name(), $type) : \sprintf('type "%s"', $type),
                    $runsOn,
                    $provider::class,
                ), ['type' => $type, 'server' => $serverName]);
            }
        }
    }

    /**
     * Logs a warning for each Eloquent-only filter or sort an identified `MorphToMany` of
     * `$type` runs on its link rows somewhere the Eloquent provider doesn't query them. Its
     * endpoints filter and sort the rows through `$type`'s provider when the relation declares
     * their fields, else in memory. The first page that renders with a parent is sorted in
     * memory by the relation's default order, unless the relation pages only by cursor.
     */
    private function warnEloquentOnlyLinkRowCriteria(string $serverName, string $type, MorphToMany $relation): void
    {
        if ($this->logger === null) {
            return;
        }

        $provider = $this->providers->supportsType($type) ? $this->providers->forType($type) : null;
        $rows = $relation->linkRowFields() !== null && $provider instanceof LinkRowQueryInterface ? $provider : null;
        $byCursor = $relation->pagination($this->servers->get($serverName)->defaultPaginator()) instanceof CursorPaginator;

        $queried = self::eloquentOnly([...LinkRowQuery::filters($relation), ...LinkRowQuery::sorts($relation)]);
        $defaults = self::eloquentOnly(\array_map(static fn(SortDirective $directive): SortInterface => $directive->sort, RelationSorts::ownDefault($relation)));
        foreach ([...$queried, ...$defaults] as $item) {
            $where = match (true) {
                $rows === null => 'its link rows are filtered and sorted in memory, so a request using it is a 500',
                !$rows instanceof EloquentDataProvider => \sprintf('its link rows are queried by %s, so a request using it is a 500 unless that provider applies it itself', $rows::class),
                !$byCursor && \in_array($item, $defaults, true) => 'the first page it renders with a parent is sorted in memory, so rendering one is a 500',
                default => null,
            };
            if ($where === null) {
                continue;
            }

            $this->logger->warning(\sprintf(
                'The %s "%s" (%s) of relation "%s" on type "%s" runs only on the Eloquent provider, but %s.',
                $item instanceof SortInterface ? 'sort' : 'filter',
                $item->key(),
                $item::class,
                $relation->name(),
                $type,
                $where,
            ), ['type' => $type, 'server' => $serverName]);
        }
    }

    /**
     * The Eloquent-only filters and sorts among `$items`, a group's children included.
     *
     * @param list<FilterInterface|SortInterface> $items
     *
     * @return list<FilterInterface|SortInterface>
     */
    private static function eloquentOnly(array $items): array
    {
        $found = [];
        foreach ($items as $item) {
            if ($item instanceof WhereGroup) {
                \array_push($found, ...self::eloquentOnly($item->children));
            } elseif ($item instanceof AppliesToEloquentQueryBuilder || $item instanceof OrdersEloquentQueryBuilder) {
                $found[] = $item;
            }
        }

        return $found;
    }

    private static function pagesByCursor(?PaginatorInterface $paginator): bool
    {
        if ($paginator instanceof MultiPaginator) {
            foreach ($paginator->children() as $child) {
                if (self::pagesByCursor($child)) {
                    return true;
                }
            }

            return false;
        }

        return $paginator instanceof CursorPaginator;
    }

    /**
     * A queried `MorphToMany`'s closure only ever pages by offset, so neither its own
     * paginator nor the server's fallback may be a cursor one.
     *
     * @param list<string> $problems
     */
    private function guardQueriedPaging(string $serverName, string $type, array &$problems): void
    {
        $server = $this->servers->get($serverName);
        foreach ($this->types->relationsFor($server, $type) as $relation) {
            if (!$relation instanceof MorphToMany) {
                continue;
            }

            try {
                LinkRowQuery::assertOffsetPaginated($relation, $server->defaultPaginator());
            } catch (\LogicException $e) {
                $problems[] = $e->getMessage();
            }
        }
    }

    /**
     * Logs, as a notice rather than a problem, each identified `MorphToMany` on `$type` whose
     * link rows an `identifiedBy()` closure reads, so every request serves them in memory.
     */
    private function noteInMemoryLinkRows(string $serverName, string $type): void
    {
        if ($this->logger === null) {
            return;
        }

        $server = $this->servers->get($serverName);
        foreach ($this->types->relationsFor($server, $type) as $relation) {
            $notice = $relation instanceof MorphToMany ? LinkRowQuery::inMemoryNotice($relation, $server->defaultPaginator()) : null;
            if ($notice !== null) {
                $this->logger->notice($notice, ['type' => $type, 'server' => $serverName]);
            }
        }
    }

    /**
     * Logs, as warnings rather than problems, how a type an Eloquent model serves looks its
     * rows up by id: a computed id or one rendered by `serializeUsing()` with no encoder,
     * whose wire id is compared with the primary key exactly as sent; a model whose
     * `getRouteKeyName()` is neither its primary key nor the column the `Id` reads, which the
     * package never reads; and a relation declaring `storesAlternateKeys()` when none of its
     * types reads its id from an alternate key. None stops the build, since each can be
     * deliberate.
     */
    private function warnAboutIds(string $serverName, string $type): void
    {
        $class = $this->eloquentModelClassFor($type);
        $resource = $this->types->resourceFor($this->servers->get($serverName), $type);
        if ($this->logger === null || $class === null || !$resource instanceof AbstractResource) {
            return;
        }

        $context = ['type' => $type, 'server' => $serverName];
        $model = new $class();
        $id = AlternateKeys::idOf($resource);
        if ($id !== null && ($id->column() === null || $id->rendersThroughSerializeHook()) && $id->encoder() === null) {
            $this->logger->warning(\sprintf(
                'The id of type "%s" is computed or rendered by serializeUsing() and has no encoder, so a wire id is looked up as the primary key of %s exactly as sent. Give the Id an encoder whose decode() returns the primary key.',
                $type,
                $class,
            ), $context);
        }

        // An Id reading a column the table lacks, such as the default `id` over a model keyed
        // by `code`, can't look a row up. Skipped when the schema can't be read.
        $alternate = AlternateKeys::alternateColumn($model, $id);
        if ($alternate !== null && !$model->hasGetMutator($alternate) && !$model->hasAttributeMutator($alternate)) {
            try {
                $columns = $model->getConnection()->getSchemaBuilder()->getColumnListing($model->getTable());
            } catch (\Throwable) {
                $columns = [];
            }
            if ($columns !== [] && !\in_array($alternate, $columns, true)) {
                $this->logger->warning(\sprintf(
                    'The id of type "%s" is read from "%s", which is not a column of %s\'s table "%s", so no row can be looked up by it. Declare Id::make(\'%s\') when the id is the primary key, or point the Id at the column that holds it.',
                    $type,
                    $alternate,
                    $class,
                    $model->getTable(),
                    $model->getKeyName(),
                ), $context);
            }
        }

        $lookup = $alternate ?? $model->getKeyName();
        $routeKey = $model->getRouteKeyName();
        if ($routeKey !== $model->getKeyName() && $routeKey !== $lookup) {
            $this->logger->warning(\sprintf(
                'The model %s of type "%s" names "%s" as its route key, but the package looks its rows up by "%s", the column its Id reads, and never reads getRouteKeyName(). Declare Id::make(\'%s\') to look them up by the route key.',
                $class,
                $type,
                $routeKey,
                $lookup,
                $routeKey,
            ), $context);
        }

        foreach ($resource->allFields() as $field) {
            if ((!$field instanceof MorphTo && !$field instanceof MorphToMany) || !$field->storesAlternateKeys()) {
                continue;
            }

            $known = \array_map(fn(string $related): ?bool => $this->hasAlternateKey($serverName, $related), $field->relatedTypes());
            if (!\in_array(true, $known, true) && \in_array(false, $known, true)) {
                $this->logger->warning(\sprintf(
                    'Relation "%s" of type "%s" declares storesAlternateKeys(), but none of its types (%s) reads its id from an alternate key, so its pairs hold primary keys either way.',
                    $field->name(),
                    $type,
                    \implode(', ', $field->relatedTypes()),
                ), $context);
            }
        }
    }

    /**
     * Whether `$type`'s `Id` reads an alternate key of the model serving it, or `null` when no
     * Eloquent model serves it.
     */
    private function hasAlternateKey(string $serverName, string $type): ?bool
    {
        $class = $this->eloquentModelClassFor($type);
        if ($class === null) {
            return null;
        }
        $resource = $this->types->resourceFor($this->servers->get($serverName), $type);

        return AlternateKeys::alternateColumn(new $class(), AlternateKeys::idOf($resource instanceof AbstractResource ? $resource : null)) !== null;
    }

    /**
     * @param list<string> $problems
     */
    private function guardExactlyOneId(string $serverName, string $type, array &$problems): void
    {
        $resource = $this->types->resourceFor($this->servers->get($serverName), $type);
        if (!$resource instanceof AbstractResource) {
            return;
        }

        $idFields = \array_filter(
            $resource->allFields(),
            static fn(FieldInterface $field): bool => $field instanceof Id,
        );

        if (\count($idFields) !== 1) {
            $problems[] = \sprintf(
                'The JSON:API resource for type "%s" must declare exactly one Id field, found %d. '
                . 'Add Id::make() to its fields().',
                $type,
                \count($idFields),
            );
        }
    }

    /**
     * Asserts that every candidate serializer of a polymorphic relation declared on
     * `$type` discriminates members by class — i.e. an `AbstractResource` candidate
     * overrides {@see AbstractResource::getType()}. A candidate that does not override it
     * returns `static::$type` unconditionally and so silently claims (and mis-serializes)
     * members of its siblings' types. A relation that stores its targets' identifiers (an
     * identified `MorphTo` or `MorphToMany`) is exempt: its stored pair names each target's
     * type.
     *
     * @param list<string> $problems
     */
    private function guardPolymorphicDiscrimination(string $serverName, string $type, array &$problems): void
    {
        $server = $this->servers->get($serverName);

        foreach ($this->types->relationsFor($server, $type) as $relation) {
            $relatedTypes = $relation->relatedTypes();
            if (\count($relatedTypes) < 2) {
                continue; // a monomorphic relation never compares getType()
            }

            if ($relation instanceof StoresIdentifiersInterface && $relation->storesIdentifiers()) {
                continue;
            }

            foreach ($relatedTypes as $candidateType) {
                if (!$server->hasResourceFor($candidateType)) {
                    continue;
                }

                // core's resourceFor() returns an AbstractResource for a registered type;
                // getType() is the discriminator core's resolveSerializer() compares.
                $candidate = $server->resourceFor($candidateType);

                $declaringClass = (new \ReflectionMethod($candidate, 'getType'))->getDeclaringClass()->getName();
                if ($declaringClass === AbstractResource::class) {
                    $problems[] = \sprintf(
                        'The polymorphic relationship "%s" on type "%s" lists candidate type "%s", whose '
                        . 'resource (%s) does not override getType(): it returns its static $type for every '
                        . 'object, so it would silently claim and mis-serialize members of the relationship\'s '
                        . 'other types. Override getType() to discriminate the member by class (e.g. with instanceof).',
                        $relation->name(),
                        $type,
                        $candidateType,
                        $candidate::class,
                    );
                }
            }
        }
    }

    /**
     * For an Eloquent-backed type, asserts that every relation READ off the model names a
     * real method on it. The method the runtime resolves is `column() ?? name()` — the
     * same member the {@see EloquentDataProvider}'s batchers call — so a `storedAs()`
     * alias is honoured, and a relation carrying an `extractUsing()`/`serializeUsing()`
     * closure is skipped outright: its value comes from the closure, never from a model
     * method, so a missing method is not a defect. So is a monomorphic relation whose related type
     * has its own provider ({@see DataProviderRegistry::scopedRelatedProvider()}), which that
     * provider reads for the parent. A typo'd relation name on a plain
     * relation would otherwise fail at runtime. Gated on the type resolving to an
     * {@see EloquentDataProvider} model, so a POPO / in-memory type is skipped.
     *
     * @param list<string> $problems
     */
    private function guardEloquentRelationMethods(string $serverName, string $type, array &$problems): void
    {
        $modelClass = $this->eloquentModelClassFor($type);
        if ($modelClass === null) {
            return;
        }

        $server = $this->servers->get($serverName);

        foreach ($this->types->relationsFor($server, $type) as $relation) {
            if ($this->hasValueClosure($relation)) {
                continue; // extractUsing/serializeUsing supplies the value — no model method needed
            }

            // A queried relation's closure reads its members; the model never holds them.
            if ($relation instanceof MorphToMany && $relation->isQueried()) {
                continue;
            }

            // An inverse is read from another type's link rows, whatever methods the model has.
            if (InverseRelations::reads($relation)) {
                continue;
            }

            // The related type's own provider reads it for the parent, so it is never read off the model.
            if (Polymorphism::isMonomorphic($relation) && $this->providers->scopedRelatedProvider($type, $relation->relatedTypes()[0]) !== null) {
                continue;
            }

            $method = $relation->column() ?? $relation->name();
            if (!\method_exists($modelClass, $method)) {
                $problems[] = \sprintf(
                    'The relationship "%s" on type "%s" resolves to method "%s", which does not exist on its '
                    . 'Eloquent model %s. Add %s() to the model, rename the relation (or its storedAs alias) to '
                    . 'an existing relation method, or resolve the value with extractUsing().',
                    $relation->name(),
                    $type,
                    $method,
                    $modelClass,
                    $method,
                );
            }
        }
    }

    /**
     * Whether the relation's read path is supplied by a value closure —
     * {@see \haddowg\JsonApi\Resource\Field\AbstractFieldBuilder::extractUsing()} or
     * {@see \haddowg\JsonApi\Resource\Field\AbstractFieldBuilder::serializeUsing()} — rather than
     * a member read off the model. A built relation stores those hooks on its immutable
     * field-state snapshot (the `state` property) rather than as direct properties, so both
     * the relation object and that snapshot are inspected. Core exposes no accessor for the
     * closures, so they are read reflectively; a relation carrying neither reports `false`.
     */
    private function hasValueClosure(RelationInterface $relation): bool
    {
        $carriers = [$relation];

        $relationReflection = new \ReflectionObject($relation);
        if ($relationReflection->hasProperty('state')) {
            $state = $relationReflection->getProperty('state')->getValue($relation);
            if (\is_object($state)) {
                $carriers[] = $state;
            }
        }

        foreach ($carriers as $carrier) {
            $reflection = new \ReflectionObject($carrier);

            foreach (['extractUsing', 'serializeUsing'] as $propertyName) {
                if (!$reflection->hasProperty($propertyName)) {
                    continue;
                }

                if ($reflection->getProperty($propertyName)->getValue($carrier) instanceof \Closure) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * For an Eloquent-backed type, asserts that every sortable field and column-backed
     * filter resolves to a real column on the model's table (accepting cast keys). A
     * `->sortable()` field or a column-backed filter whose column was renamed in a
     * migration would otherwise `QueryException`-500 on the first `?sort=`/`?filter=`
     * request; this catches it at deploy.
     *
     * A qualified (dotted) column path targets another table and is not validated here; a
     * custom (computed / multi-column) sort carries no single column; a relationship / id /
     * presence filter carries no `column` — all are skipped. Schema introspection failures
     * (no migrated DB at build time) skip the type entirely, so a missing connection never
     * fails the deploy for the wrong reason.
     *
     * @param list<string> $problems
     */
    private function guardSortableFilterableColumns(string $serverName, string $type, array &$problems): void
    {
        $modelClass = $this->eloquentModelClassFor($type);
        if ($modelClass === null) {
            return;
        }

        $resource = $this->types->resourceFor($this->servers->get($serverName), $type);
        if (!$resource instanceof AbstractResource) {
            return;
        }

        try {
            $model = new $modelClass();
            $columns = $model->getConnection()->getSchemaBuilder()->getColumnListing($model->getTable());
            $casts = $model->getCasts();
        } catch (\Throwable) {
            return; // schema not introspectable at build time — a different concern
        }
        if ($columns === []) {
            return; // table absent / not introspectable — treat as unavailable
        }

        $known = static function (string $column) use ($columns, $casts): bool {
            // A qualified/related path targets another table — not validated here.
            if (\str_contains($column, '.')) {
                return true;
            }

            return \in_array($column, $columns, true) || \array_key_exists($column, $casts);
        };

        foreach ($resource->allSorts() as $sort) {
            // A sort or filter reaching through relations names a column of another model.
            if ($sort instanceof SortByField && $sort->through === null && !$known($sort->column)) {
                $problems[] = \sprintf(
                    'The sortable "%s" on type "%s" resolves to column "%s", which is not on the Eloquent '
                    . 'model %s\'s table "%s". Rename the sort column, add the column, or drop ->sortable().',
                    $sort->key(),
                    $type,
                    $sort->column,
                    $modelClass,
                    $model->getTable(),
                );
            }
        }

        foreach (self::columnComparisons($resource->allFilters()) as $filter) {
            foreach ($filter->throughRelations() === null ? [$filter->column, $filter->otherColumn] : [$filter->column] as $column) {
                if (!$known(EloquentFilterHandler::foreignKeyOf($model, $column))) {
                    $problems[] = \sprintf(
                        'The filter "%s" on type "%s" compares column "%s", which is not on the Eloquent model '
                        . '%s\'s table "%s". Rename the compared column, add the column, or drop the filter.',
                        $filter->key(),
                        $type,
                        $column,
                        $modelClass,
                        $model->getTable(),
                    );
                }
            }
        }

        foreach ($resource->allFilters() as $filter) {
            // A column comparison names two columns, checked above.
            $column = ($filter instanceof ReachesThrough && $filter->throughRelations() !== null) || $filter instanceof WhereColumn ? null : $this->filterColumn($filter);
            if ($column !== null && !$known($column)) {
                $problems[] = \sprintf(
                    'The filter "%s" on type "%s" resolves to column "%s", which is not on the Eloquent model '
                    . '%s\'s table "%s". Rename the filter column, add the column, or drop the filter.',
                    $filter->key(),
                    $type,
                    $column,
                    $modelClass,
                    $model->getTable(),
                );
            }
        }
    }

    /**
     * Each {@see WhereColumn} among `$filters`, at any depth of a group.
     *
     * @param list<FilterInterface> $filters
     *
     * @return list<WhereColumn>
     */
    private static function columnComparisons(array $filters): array
    {
        $found = [];
        foreach ($filters as $filter) {
            if ($filter instanceof WhereGroup) {
                \array_push($found, ...self::columnComparisons($filter->children));
            } elseif ($filter instanceof WhereColumn) {
                $found[] = $filter;
            }
        }

        return $found;
    }

    /**
     * The single table column a column-backed filter targets (its public `column`
     * property), or `null` for a relationship / id / presence / computed filter that
     * carries none.
     */
    private function filterColumn(FilterInterface $filter): ?string
    {
        $reflection = new \ReflectionObject($filter);
        if (!$reflection->hasProperty('column')) {
            return null;
        }

        $property = $reflection->getProperty('column');
        if (!$property->isPublic()) {
            return null;
        }

        $value = $property->getValue($filter);

        return \is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * The Eloquent model FQCN backing `$type`, or `null` when the type is not served by
     * an {@see EloquentDataProvider} (a POPO / in-memory type has no model to introspect).
     *
     * @return class-string<Model>|null
     */
    private function eloquentModelClassFor(string $type): ?string
    {
        if (!$this->providers->supportsType($type)) {
            return null;
        }

        $provider = $this->providers->forType($type);

        return $provider instanceof EloquentDataProvider ? $provider->modelClassFor($type) : null;
    }
}
