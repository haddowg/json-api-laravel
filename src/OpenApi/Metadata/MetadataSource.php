<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\OpenApi\Metadata;

use haddowg\JsonApi\Exception\ClassListErrorSource;
use haddowg\JsonApi\Exception\ErrorCatalogSourceInterface;
use haddowg\JsonApi\OpenApi\Metadata\OperationKey;
use haddowg\JsonApi\OpenApi\Metadata\OperationType;
use haddowg\JsonApi\OpenApi\Metadata\RelationMetadataInterface;
use haddowg\JsonApi\OpenApi\Metadata\ServerMetadataInterface;
use haddowg\JsonApi\OpenApi\Metadata\TypeMetadataInterface;
use haddowg\JsonApi\OpenApi\Tag;
use haddowg\JsonApi\Pagination\CursorPaginator;
use haddowg\JsonApi\Pagination\PaginatorInterface;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\ConditionalRelationInterface;
use haddowg\JsonApi\Resource\Field\ForeignKey;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\HasOne;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Mode;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Filter\RelationHop;
use haddowg\JsonApi\Serializer\DeclaresDocumentMetaInterface;
use haddowg\JsonApi\Serializer\IncludeControlsInterface;
use haddowg\JsonApi\Serializer\SelfLinkAwareInterface;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApiLaravel\Atomic\AtomicParticipation;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiSerializer;
use haddowg\JsonApiLaravel\Authorization\OperationSecurityFacts;
use haddowg\JsonApiLaravel\DataPersister\DataPersisterInterface;
use haddowg\JsonApiLaravel\DataPersister\DataPersisterRegistry;
use haddowg\JsonApiLaravel\DataPersister\DeclaresWriteRefusalsInterface;
use haddowg\JsonApiLaravel\DataPersister\Eloquent\EloquentDataPersister;
use haddowg\JsonApiLaravel\DataPersister\InMemoryDataPersister;
use haddowg\JsonApiLaravel\DataPersister\ReportsCurrentOwners;
use haddowg\JsonApiLaravel\DataPersister\WritesForeignKeysInterface;
use haddowg\JsonApiLaravel\DataProvider\DataProviderRegistry;
use haddowg\JsonApiLaravel\DataProvider\IdentifiedMorphMembers;
use haddowg\JsonApiLaravel\DataProvider\PivotRowRelationRouter;
use haddowg\JsonApiLaravel\DataProvider\Polymorphism;
use haddowg\JsonApiLaravel\DataProvider\RelationCriteriaFactory;
use haddowg\JsonApiLaravel\Discovery\Discovery;
use haddowg\JsonApiLaravel\Discovery\ResourceDescriptor;
use haddowg\JsonApiLaravel\Discovery\SerializerDescriptor;
use haddowg\JsonApiLaravel\Http\SunsetDate;
use haddowg\JsonApiLaravel\OpenApi\DocumentUrlProvider;
use haddowg\JsonApiLaravel\Operation\MemberMoveRule;
use haddowg\JsonApiLaravel\Operation\Operation;
use haddowg\JsonApiLaravel\Operation\RelationFillHook;
use haddowg\JsonApiLaravel\Scope\ScopeTables;
use haddowg\JsonApiLaravel\Server\ServerRegistry;
use haddowg\JsonApiLaravel\Server\TypeMetadataResolver;

/**
 * The package's implementation of core's OpenAPI metadata contract
 * — it builds, for one server, the {@see ServerMetadataInterface} (with its
 * {@see TypeMetadataInterface} family) the core
 * {@see \haddowg\JsonApi\OpenApi\OpenApiProjector} projects into an OpenAPI document.
 *
 * It reads the live registry — the discovered {@see ResourceDescriptor}s (the
 * per-server type list with each type's uriType / operations / policy-ability
 * overrides), the {@see TypeMetadataResolver} (resource + relations), the resource's own
 * {@see Id} field (client-id policy + route pattern), an optional
 * {@see ActionMetadataProviderInterface} (custom actions, bound by the sibling action
 * subsystem) — and folds in the config-shaped {@see ServerDocumentConfig} (info /
 * advertised servers / tag definitions / security schemes, from `jsonapi.openapi.*`).
 *
 * This is the byte-compat seam: it must feed the projector the SAME
 * facts the Symfony bundle's `MetadataSource` does, so `json-api-ts` codegen consumes
 * either backend unchanged. Field decisions mirror the bundle exactly:
 *
 *  - **`sorts:`** uses `allSorts()`, not `sorts()` — the field-`->sortable()` union plus
 *    explicit overrides (missing this drops the `sort` param for the common case).
 *  - **`securedOperations`/`publicOperations`** are projected from the type's
 *    authorization config. An operation is **secured** (the projector emits the document
 *    security requirement + a `401`) when its {@see ResourceDescriptor::$abilities} entry is
 *    a string (a declared/renamed Gate ability) or `true` (documentation-only, external
 *    enforcement), OR the type declares a dedicated `policy:` class (every exposed operation,
 *    minus any explicitly disabled with `false`) — so a policy-secured type does not project
 *    as unsecured. An entry of `false` (the check disabled) is **public** (an operation-level
 *    `security: []`); an unsecured, policy-less operation inherits the document-level default.
 *    This is the Laravel translation of the bundle's Symfony security-expression projection:
 *    the *document* carries the same security/401 shape, projected from policy/ability config
 *    instead of expressions (OpenAPI security stays config/attribute-declared;
 *    a Gate/policy registered without an attribute declaration is deliberately not projected).
 *  - **`idPattern`** is the un-anchored `{id}` regex the resource's {@see Id} declares;
 *    core's `OperationProjector` anchors it as `^(?:…)$`.
 *  - **`pageSchema`** is the resolved paginator's self-described `page[…]` object schema
 *    (`resource->pagination(serverDefault)->describePageSchema()`, a `oneOf` menu for a
 *    `MultiPaginator`); `null` for an unpaginated type or a to-one relation.
 *  - **`alwaysCounts`** comes from the same paginator: `true` when its `wantsCount()` is,
 *    unless it is a cursor, which the handler never counts.
 *  - **`tags`** are the explicit `#[AsJsonApiResource(tags: …)]` refs, else the
 *    humanized-type default ({@see TagNameResolver}); a custom action with no tags of its
 *    own inherits the mount type's explicit tags (then the default), exactly as the bundle
 *    resolves them.
 */
final class MetadataSource
{
    /**
     * @var list<ErrorCatalogSourceInterface>|null
     */
    private ?array $errorSources = null;

    /**
     * @param array<string, ServerDocumentConfig> $configByServer the per-server document config, keyed by server name; a server with no entry uses defaults
     * @param list<string>                         $serverNames    the declared server names (`default` first), the same per-server type source `forServer()` reads
     * @param bool                                 $atomicEnabled  whether the Atomic Operations extension is enabled (`jsonapi.atomic_operations.enabled`); when true every server's document gains the atomic endpoint
     * @param string                               $atomicPath     the path the per-server atomic endpoint is served at (`jsonapi.atomic_operations.path`)
     * @param list<string>|null                    $atomicScopes   the OAuth scopes the atomic endpoint needs (`jsonapi.atomic_operations.scopes`; null asks the scope resolver)
     * @param ScopeTables|null                     $scopes         the scope tables each server's metadata hands the projector; null declares none
     * @param iterable<mixed>                      $taggedErrorSources the application's own {@see ErrorCatalogSourceInterface} instances (the bindings tagged {@see \haddowg\JsonApiLaravel\JsonApiServiceProvider::ERROR_SOURCE_TAG}), appended after the discovered errors; read once, on first use
     */
    public function __construct(
        private readonly ServerRegistry $servers,
        private readonly Discovery $discovery,
        private readonly TypeMetadataResolver $types,
        private readonly TagNameResolver $tagNames,
        private readonly IncludePathResolver $includePaths,
        private readonly array $serverNames = [ServerRegistry::DEFAULT_SERVER],
        private readonly array $configByServer = [],
        private readonly bool $atomicEnabled = false,
        private readonly string $atomicPath = '/operations',
        private readonly ?ActionMetadataProviderInterface $actions = null,
        private readonly ?PrefixServers $prefixServers = null,
        private readonly RelationCriteriaFactory $relationCriteria = new RelationCriteriaFactory(),
        private readonly ?DocumentUrlProvider $documentUrls = null,
        private readonly ?array $atomicScopes = null,
        private readonly ?ScopeTables $scopes = null,
        private readonly iterable $taggedErrorSources = [],
        private readonly ?OperationSecurityFacts $securityFacts = null,
        private readonly ?DataPersisterRegistry $persisters = null,
        private readonly ?DataProviderRegistry $providers = null,
    ) {}

    /**
     * The application's described-error sources, built once: the discovered errors first,
     * then the tagged sources in registration order, as the Symfony bundle orders its scanned
     * and tagged sources. A tagged source is a runtime object, so it is never part of the
     * discovery snapshot; a {@see \haddowg\JsonApi\Exception\ScopedErrorSource} among them
     * scopes a class however it reached the catalogue.
     *
     * Every server gets the same set: an exception class carries no server affinity the
     * way a resource does, and the Symfony bundle makes the same call, so a document
     * generated from either adapter catalogues the same codes.
     *
     * @return list<ErrorCatalogSourceInterface>
     */
    private function errorSources(): array
    {
        if ($this->errorSources === null) {
            $errors = $this->discovery->errors();
            $sources = $errors === [] ? [] : [new ClassListErrorSource(...$errors)];
            foreach ($this->taggedErrorSources as $source) {
                if (!$source instanceof ErrorCatalogSourceInterface) {
                    throw new \LogicException(\sprintf(
                        'A binding tagged "%s" must implement %s, got %s.',
                        \haddowg\JsonApiLaravel\JsonApiServiceProvider::ERROR_SOURCE_TAG,
                        ErrorCatalogSourceInterface::class,
                        \get_debug_type($source),
                    ));
                }
                $sources[] = $source;
            }
            $this->errorSources = $sources;
        }

        return $this->errorSources;
    }

    /**
     * The complete OpenAPI metadata for `$serverName` (the implicit `default` when
     * null), ready for the core projector.
     */
    public function forServer(?string $serverName = null): ServerMetadataInterface
    {
        $serverName ??= ServerRegistry::DEFAULT_SERVER;
        $server = $this->servers->get($serverName);
        $config = $this->configByServer[$serverName] ?? new ServerDocumentConfig();

        $types = $this->typesFor($serverName, $server);

        return new ServerMetadata(
            title: $config->title ?? $this->defaultTitle($serverName),
            version: $config->version ?? '1.0.0',
            description: $config->description,
            contact: $config->contact,
            license: $config->license,
            servers: $config->servers !== [] ? $config->servers : $this->defaultServers($serverName, $server),
            jsonApiVersion: $server->jsonApiVersion(),
            tags: $this->tagDefinitions($config, $types),
            securitySchemes: $config->securitySchemes,
            defaultSecurity: $config->defaultSecurity,
            externalDocs: $config->externalDocs,
            types: $types,
            atomicOperations: $this->atomicOperations(\array_map(static fn(TypeMetadataInterface $type): array => [$serverName, $type], $types)),
            profiles: $this->profileUris($server),
            errorSources: $this->errorSources(),
            rendersLinkObjects: $server->rendersLinkObjects(),
            documentUrl: $this->documentUrls?->forServer($serverName),
            rejectsReadOnlyAttributes: $server->rejectsReadOnlyAttributes(),
            rejectsReadOnlyRelationships: $server->rejectsReadOnlyRelationships(),
            generatesExamples: $config->generatesExamples,
            scopes: $this->scopes,
            scopeServer: $serverName,
            security: $this->securityFor(static fn(): string => $serverName, $types),
            strictQueryParameters: $server->strictQueryParameters(),
            maxIncludeDepth: $server->maxIncludeDepth(),
            through: $this->throughFor(static fn(): string => $serverName),
            withholdsData: $this->withholdsDataFor(static fn(): string => $serverName),
            pivotRows: $this->providers !== null ? new PivotRowRelationRouter($this->providers) : null,
        );
    }

    /**
     * Answers {@see ServerMetadata::canDenyAccess()} and
     * {@see ServerMetadata::canRequireAuthentication()} from the Gate and route middleware
     * of the server `$serverOf` names for a type, the batch asked about with no type.
     *
     * @param \Closure(?string): string   $serverOf
     * @param list<TypeMetadataInterface> $types
     *
     * @return (\Closure(?TypeMetadataInterface, OperationKey, bool): bool)|null
     */
    private function securityFor(\Closure $serverOf, array $types): ?\Closure
    {
        $facts = $this->securityFacts;
        if ($facts === null) {
            return null;
        }

        return static fn(?TypeMetadataInterface $type, OperationKey $operation, bool $access): bool => $access
            ? $facts->canDenyAccess($serverOf($type?->type()), $types, $type, $operation)
            : $facts->canRequireAuthentication($serverOf($type?->type()), $types, $type, $operation);
    }

    /**
     * Answers {@see ServerMetadata::canRefuseThrough()} from the Gate of the server `$serverOf`
     * names for the type declaring a hop's relation.
     *
     * @param \Closure(?string): string $serverOf
     *
     * @return (\Closure(RelationHop): bool)|null
     */
    private function throughFor(\Closure $serverOf): ?\Closure
    {
        $facts = $this->securityFacts;

        return $facts === null ? null : static fn(RelationHop $hop): bool => $facts->canRefuseThrough($serverOf($hop->parentType), $hop);
    }

    /**
     * Answers {@see ServerMetadata::canWithholdRelationData()} from the Gate of the server
     * `$serverOf` names for the type declaring the relation. With no security facts it answers
     * yes, so no relationship object claims `data` it can't vouch for.
     *
     * @param \Closure(?string): string $serverOf
     *
     * @return \Closure(TypeMetadataInterface, RelationMetadataInterface): bool
     */
    private function withholdsDataFor(\Closure $serverOf): \Closure
    {
        $facts = $this->securityFacts;

        return static fn(TypeMetadataInterface $type, RelationMetadataInterface $relation): bool => $facts === null || $facts->canWithholdRelationData($serverOf($type->type()), $type->type(), $relation);
    }

    /**
     * The **combined** OpenAPI metadata spanning every declared server in one document
     * — the source for `multi_server: combined`. It unions every
     * server's types (asserting non-colliding JSON:API types across servers, since one
     * document cannot carry two components for the same type), concatenates the
     * advertised base URIs, and dedupes the tag definitions and security schemes.
     *
     * The `info` block and the document-level default security come from the `default`
     * server's config — there is one combined document, so it carries one info block.
     *
     * @throws \LogicException when two servers declare the same JSON:API type
     */
    public function combined(): ServerMetadataInterface
    {
        $defaultConfig = $this->configByServer[ServerRegistry::DEFAULT_SERVER] ?? new ServerDocumentConfig();
        $defaultServer = $this->servers->get(ServerRegistry::DEFAULT_SERVER);

        $types = [];
        $typeNames = [];
        $advertised = [];
        $securitySchemes = [];
        $serverOfType = [];
        $strict = false;
        $maxIncludeDepth = $defaultServer->maxIncludeDepth();
        foreach ($this->serverNames as $serverName) {
            $server = $this->servers->get($serverName);
            // One document answers for every server: a code any of them can raise is offered.
            $strict = $strict || $server->strictQueryParameters();
            if (($maxIncludeDepth ?? 0) < 1 && ($server->maxIncludeDepth() ?? 0) > 0) {
                $maxIncludeDepth = $server->maxIncludeDepth();
            }
            $config = $this->configByServer[$serverName] ?? new ServerDocumentConfig();

            foreach ($this->typesFor($serverName, $server) as $type) {
                if (\in_array($type->type(), $typeNames, true)) {
                    throw new \LogicException(\sprintf(
                        'Cannot build a combined OpenAPI document: the JSON:API type "%s" is declared on more than one server. Combined mode requires non-colliding types across servers.',
                        $type->type(),
                    ));
                }

                $types[] = $type;
                $typeNames[] = $type->type();
                $serverOfType[$type->type()] = $serverName;
            }

            foreach (($config->servers !== [] ? $config->servers : $this->defaultServers($serverName, $server)) as $advertisedServer) {
                $advertised[$advertisedServer->url] ??= $advertisedServer;
            }

            foreach ($config->securitySchemes as $name => $scheme) {
                $securitySchemes[$name] ??= $scheme;
            }
        }

        return new ServerMetadata(
            title: $defaultConfig->title ?? $this->defaultTitle(ServerRegistry::DEFAULT_SERVER),
            version: $defaultConfig->version ?? '1.0.0',
            description: $defaultConfig->description,
            contact: $defaultConfig->contact,
            license: $defaultConfig->license,
            servers: \array_values($advertised),
            jsonApiVersion: $defaultServer->jsonApiVersion(),
            tags: $this->tagDefinitions($defaultConfig, $types),
            securitySchemes: $securitySchemes,
            defaultSecurity: $defaultConfig->defaultSecurity,
            externalDocs: $defaultConfig->externalDocs,
            types: $types,
            atomicOperations: $this->atomicOperations(\array_map(static fn(TypeMetadataInterface $type): array => [$serverOfType[$type->type()], $type], $types)),
            // One combined document carries one `jsonapi` object, so its profile enum
            // reflects the default server's registered set (mirroring how the info block
            // and JSON:API version come from the default server).
            profiles: $this->profileUris($defaultServer),
            errorSources: $this->errorSources(),
            // Link form and document URL follow the default server too, as the info block does.
            rendersLinkObjects: $defaultServer->rendersLinkObjects(),
            documentUrl: $this->documentUrls?->forServer(ServerRegistry::DEFAULT_SERVER),
            // The catalogue lists the refusal when any server can answer it.
            rejectsReadOnlyAttributes: \array_filter($this->serverNames, fn(string $name): bool => $this->servers->get($name)->rejectsReadOnlyAttributes()) !== [],
            rejectsReadOnlyRelationships: \array_filter($this->serverNames, fn(string $name): bool => $this->servers->get($name)->rejectsReadOnlyRelationships()) !== [],
            // The examples switch follows the default server, as the info block does.
            generatesExamples: $defaultConfig->generatesExamples,
            // The servers' tables, merged: the types do not collide, so neither do their entries.
            scopes: $this->scopes,
            // The one atomic endpoint the document lists is the default server's.
            security: $this->securityFor(static fn(?string $type): string => $serverOfType[$type ?? ''] ?? ServerRegistry::DEFAULT_SERVER, $types),
            strictQueryParameters: $strict,
            maxIncludeDepth: $maxIncludeDepth,
            through: $this->throughFor(static fn(?string $type): string => $serverOfType[$type ?? ''] ?? ServerRegistry::DEFAULT_SERVER),
            withholdsData: $this->withholdsDataFor(static fn(?string $type): string => $serverOfType[$type ?? ''] ?? ServerRegistry::DEFAULT_SERVER),
            pivotRows: $this->providers !== null ? new PivotRowRelationRouter($this->providers) : null,
        );
    }

    /**
     * The URIs of the JSON:API profiles the built {@see Server} actually registered, in
     * registration order — the set the core projector gates profile-aware OpenAPI output
     * on (the `jsonapi.profile` enum, the Countable `?withCount` parameter, the
     * Relationship Queries `relatedQuery` parameter, and the cursor page marker). Read
     * from the live registry the {@see \haddowg\JsonApiLaravel\Server\ServerFactory} built
     * (data-driven from `jsonapi.profiles`), never hardcoded — so trimming the config
     * trims the advertisement.
     *
     * @return list<string>
     */
    private function profileUris(Server $server): array
    {
        return \array_map(
            static fn(\haddowg\JsonApi\Schema\Profile\ProfileInterface $profile): string => $profile->uri(),
            $server->profiles()->all(),
        );
    }

    /**
     * The Atomic Operations extension endpoint metadata, or `null` when the extension is
     * disabled. The extension is a single global flag but the endpoint exists per server,
     * so every server's document carries the same metadata when enabled. The atomic
     * operation carries no per-endpoint security of its own (empty `security()`), so
     * core's projector falls back to the document-level default.
     *
     * @param list<array{string, TypeMetadataInterface}> $types each type the document describes, with the server it is registered on
     */
    private function atomicOperations(array $types): ?AtomicOperationsMetadata
    {
        if (!$this->atomicEnabled) {
            return null;
        }

        // The types the executor's pre-flight accepts. When it accepts every type taking a
        // write, the list says nothing a `null` doesn't, and `null` keeps the document as
        // it was before the list existed. Without persisters there is nothing to ask.
        if ($this->persisters === null) {
            return new AtomicOperationsMetadata($this->atomicPath, scopes: $this->atomicScopes);
        }
        $optedOut = [];
        foreach ($types as [$serverName, $type]) {
            foreach ($this->discovery->resourcesFor($serverName) as $descriptor) {
                if (!$descriptor->atomic) {
                    $optedOut[$serverName][$descriptor->type] = true;
                }
            }
        }
        $listed = [];
        $refuses = false;
        foreach ($types as [$serverName, $type]) {
            $persister = $this->persisters->supportsType($type->type()) ? $this->persisters->forType($type->type()) : null;
            if (AtomicParticipation::refusal($type->type(), $persister, isset($optedOut[$serverName][$type->type()])) === null) {
                $listed[] = $type->type();
            } elseif (\array_filter($type->operations(), static fn(OperationType $operation): bool => $operation !== OperationType::FetchOne && $operation !== OperationType::FetchCollection) !== []) {
                $refuses = true;
            }
        }

        return new AtomicOperationsMetadata($this->atomicPath, scopes: $this->atomicScopes, types: $refuses ? $listed : null);
    }

    /**
     * Builds the type metadata list for one server, in descriptor (discovery) order:
     * the resources first, then the standalone-serializer types — the same
     * resources-then-standalone ordering the bundle's descriptor map
     * carries, so the projected OpenAPI `paths` stay byte-compatible.
     *
     * @return list<TypeMetadataInterface>
     */
    private function typesFor(string $serverName, Server $server): array
    {
        $types = [];
        foreach ($this->discovery->resourcesFor($serverName) as $descriptor) {
            if ($descriptor->type === '') {
                continue;
            }

            $types[] = $this->buildType($server, $serverName, $descriptor);
        }

        foreach ($this->discovery->serializersFor($serverName) as $descriptor) {
            if ($descriptor->type === '') {
                continue;
            }

            $types[] = $this->buildSerializerType($server, $serverName, $descriptor);
        }

        return $types;
    }

    /**
     * Assembles a standalone-serializer type's metadata (no resource, no field inventory)
     * — the fieldless projection path. `hasFields` is
     * `false`, so core's projector emits a permissive resource object with an inline
     * `attributes: {type: object}` (no `{Type}Attributes` `$ref`), byte-identical to the
     * bundle. It carries no authorization config of its own, so it declares no
     * secured/public operations and inherits the document-level default security; a
     * resource-less type has no client-id policy, id pattern, paginator, filter/sort
     * vocabulary or include tree. Custom actions mounted on the type (if any) still project.
     */
    private function buildSerializerType(Server $server, string $serverName, SerializerDescriptor $descriptor): TypeMetadata
    {
        $type = $descriptor->type;
        $operations = $this->operations($descriptor->operations);

        return new TypeMetadata(
            type: $type,
            uriType: $descriptor->uriType,
            hasFields: false,
            fields: [],
            relations: [],
            operations: $operations,
            securedOperations: [],
            publicOperations: [],
            allowsClientId: false,
            requiresClientId: false,
            idPattern: null,
            pageSchema: null,
            countable: false,
            filters: [],
            sorts: [],
            actions: $this->actions?->forServerType($serverName, $type) ?? [],
            tags: $this->typeTags($descriptor->tags, $type),
            description: null,
            operationDescriptions: [],
            includablePaths: [],
            extensions: $descriptor->extensions,
            operationExtensions: $descriptor->operationExtensions,
            operationExamples: $this->operationExamples($descriptor->class, AsJsonApiSerializer::class),
            operationScopes: $this->operationScopes($descriptor->class, AsJsonApiSerializer::class),
            resourceClass: $descriptor->class,
            deprecatedOperations: $descriptor->deprecatedOperations,
            allowedIncludePaths: self::includeControls($server, $type)?->getAllowedIncludePaths(),
            excludedIncludePaths: self::includeControls($server, $type)?->getExcludedIncludePaths() ?? [],
            maxIncludeDepth: self::includeControls($server, $type)?->maxIncludeDepth(),
            singleton: $descriptor->singleton,
            documentMeta: self::documentMetaDeclarer($server->hasSerializerFor($type) ? $server->serializerFor($type) : null),
            requestMeta: $server->hasHydratorFor($type) ? $server->hydratorFor($type) : null,
            resourceMeta: $server->hasSerializerFor($type) ? $server->serializerFor($type) : null,
            emitsSelfLink: self::emitsSelfLink($server, $type),
        );
    }

    /**
     * The resource, or a composed type's serializer, when it declares its top-level
     * document meta.
     */
    private static function documentMetaDeclarer(?object $declarer): ?DeclaresDocumentMetaInterface
    {
        return $declarer instanceof DeclaresDocumentMetaInterface ? $declarer : null;
    }

    /**
     * The include safeguards a type applies as a document's root, through the serializer
     * the server renders it with.
     */
    private static function includeControls(Server $server, string $type): ?IncludeControlsInterface
    {
        $serializer = $server->hasSerializerFor($type) ? $server->serializerFor($type) : null;

        return $serializer instanceof IncludeControlsInterface ? $serializer : null;
    }

    /**
     * Whether the serializer the server renders a type with emits the convention `self`
     * link. Only a serializer that declares the opt-out answers no.
     */
    private static function emitsSelfLink(Server $server, string $type): bool
    {
        $serializer = $server->hasSerializerFor($type) ? $server->serializerFor($type) : null;

        return !$serializer instanceof SelfLinkAwareInterface || $serializer->emitsSelfLink();
    }

    /**
     * Assembles one type's metadata from its descriptor + the live registry.
     */
    private function buildType(Server $server, string $serverName, ResourceDescriptor $descriptor): TypeMetadata
    {
        $type = $descriptor->type;
        $resource = $this->types->resourceFor($server, $type);
        $serverDefaultPaginator = $server->defaultPaginator();
        $idField = $this->idFieldFor($resource);

        $relations = [];
        foreach ($this->types->relationsFor($server, $type) as $relation) {
            $relations[] = $this->buildRelation($server, $type, $relation, !$descriptor->relatedOnly);
        }

        $operations = $this->operations($descriptor->operations);

        $actions = $this->actions?->forServerType($serverName, $type) ?? [];

        // The resolved paginator self-describes its `page[…]` object schema (a `oneOf`
        // menu for a MultiPaginator); `null` when the type is unpaginated. The projector
        // emits the whole `page` family as one deepObject parameter carrying this schema.
        $paginator = $resource?->pagination($serverDefaultPaginator);
        $pageSchema = $paginator?->describePageSchema();

        return new TypeMetadata(
            type: $type,
            uriType: $descriptor->uriType,
            hasFields: $resource !== null,
            fields: $resource !== null ? $resource->allFields() : [],
            relations: $relations,
            operations: $operations,
            securedOperations: $this->securedOperations($descriptor, $operations),
            publicOperations: $this->publicOperations($descriptor, $operations),
            allowsClientId: $idField?->allowsClientId() ?? false,
            requiresClientId: $idField?->requiresClientId() ?? false,
            // The type's {id} route requirement (the un-anchored regex fragment a
            // uuid()/ulid()/numeric()/pattern()/matchAs() id declares), or null for an
            // unconstrained id. Core's OperationProjector anchors it as `^(?:<fragment>)$`.
            idPattern: $idField?->routePattern(),
            pageSchema: $pageSchema,
            countable: $resource?->isCountable() ?? false,
            filters: $resource !== null ? $resource->allFilters() : [],
            // allSorts(), not sorts(): the runtime accepts the field-derived sortables
            // (every `->sortable()` field) UNION the explicit sorts() overrides, so the
            // document must enumerate the same full set.
            sorts: $resource !== null ? \array_values($resource->allSorts()) : [],
            actions: $actions,
            // A related-only type has no operations to group, so it names no tag.
            tags: $descriptor->relatedOnly ? [] : $this->typeTags($descriptor->tags, $type),
            // The resource's own description method hooks (no attribute-level
            // override); the projector supplies the generated default when null.
            description: $resource?->getDescription(),
            operationDescriptions: $this->operationDescriptions($resource),
            includablePaths: $resource !== null ? $this->includePaths->pathsFor($server, $type) : [],
            responses: $descriptor->responses,
            extensions: $descriptor->extensions,
            operationExtensions: $descriptor->operationExtensions,
            // The resource's getSingularName() hook first, then the
            // #[AsJsonApiResource(singular:)] attribute; core inflects when both are null.
            singularName: $this->nonBlank($resource?->getSingularName()) ?? $descriptor->singular,
            operationExamples: $this->operationExamples($descriptor->class, AsJsonApiResource::class),
            alwaysCounts: self::alwaysCounts($paginator),
            declaredLinks: $resource?->allLinks() ?? [],
            operationScopes: $this->operationScopes($descriptor->class, AsJsonApiResource::class),
            resourceClass: $descriptor->class,
            actionLinks: $resource?->allActionLinks() ?? [],
            deprecated: self::declaresDeprecation($descriptor),
            sunset: self::sunset($descriptor),
            deprecatedOperations: $descriptor->deprecatedOperations,
            relatedOnly: $descriptor->relatedOnly,
            defaultSort: $resource?->defaultSort() ?? [],
            sortExample: $resource?->sortExample(),
            allowedIncludePaths: self::includeControls($server, $type)?->getAllowedIncludePaths(),
            excludedIncludePaths: self::includeControls($server, $type)?->getExcludedIncludePaths() ?? [],
            maxIncludeDepth: self::includeControls($server, $type)?->maxIncludeDepth(),
            singleton: $descriptor->singleton,
            documentMeta: self::documentMetaDeclarer($resource ?? ($server->hasSerializerFor($type) ? $server->serializerFor($type) : null)),
            requestMeta: $resource ?? ($server->hasHydratorFor($type) ? $server->hydratorFor($type) : null),
            resourceMeta: $resource ?? ($server->hasSerializerFor($type) ? $server->serializerFor($type) : null),
            emitsSelfLink: self::emitsSelfLink($server, $type),
        );
    }

    /**
     * Whether the type's own `#[AsJsonApiResource(deprecation:)]` deprecates it: `true` or a
     * date. The `jsonapi.defaults` layered under it for the headers do not reach the document.
     */
    private static function declaresDeprecation(ResourceDescriptor $descriptor): bool
    {
        $deprecation = $descriptor->headers['deprecation']['deprecation'] ?? null;

        return $deprecation === true || (\is_string($deprecation) && $deprecation !== '');
    }

    /**
     * The date in the type's own `#[AsJsonApiResource(sunset:)]`, or `null` when it declares
     * none or the value is not a date the document can name.
     */
    private static function sunset(ResourceDescriptor $descriptor): ?\DateTimeImmutable
    {
        $sunset = $descriptor->headers['deprecation']['sunset'] ?? null;

        return SunsetDate::parse(\is_string($sunset) ? $sunset : null);
    }

    /**
     * Whether a paginator counts on every request, decided as the handler decides it: a
     * `withCount()` opt-in counts, a cursor window never does.
     */
    private static function alwaysCounts(?PaginatorInterface $paginator): bool
    {
        return $paginator !== null && !($paginator instanceof CursorPaginator) && $paginator->wantsCount();
    }

    /**
     * The `operationExamples` a type's `#[AsJsonApiResource]` or `#[AsJsonApiSerializer]`
     * declares. They are read off the class rather than the discovery snapshot, which keeps
     * scalars only.
     *
     * @param class-string<AsJsonApiResource|AsJsonApiSerializer> $attribute
     *
     * @return array<string, \haddowg\JsonApi\OpenApi\Metadata\OperationExample|false|null>
     */
    private function operationExamples(string $class, string $attribute): array
    {
        if (!\class_exists($class)) {
            return [];
        }

        foreach ((new \ReflectionClass($class))->getAttributes($attribute) as $declared) {
            return $declared->newInstance()->operationExamples;
        }

        return [];
    }

    /**
     * The `operationScopes` a type's `#[AsJsonApiResource]` or `#[AsJsonApiSerializer]`
     * declares, read off the class as its `operationExamples` are.
     *
     * @param class-string<AsJsonApiResource|AsJsonApiSerializer> $attribute
     *
     * @return array<string, list<string>>
     */
    private function operationScopes(string $class, string $attribute): array
    {
        if (!\class_exists($class)) {
            return [];
        }

        foreach ((new \ReflectionClass($class))->getAttributes($attribute) as $declared) {
            return $declared->newInstance()->operationScopes;
        }

        return [];
    }

    private function nonBlank(?string $value): ?string
    {
        return $value !== null && \trim($value) !== '' ? $value : null;
    }

    /**
     * The per-CRUD-operation OpenAPI description overrides, keyed by
     * {@see OperationType::value}, from the resource's
     * {@see \haddowg\JsonApi\Resource\AbstractResource::describeOperation()} method hook
     * (the projector emits the generated default when null).
     *
     * @return array<string, ?string>
     */
    private function operationDescriptions(?\haddowg\JsonApi\Resource\AbstractResource $resource): array
    {
        if ($resource === null) {
            return [];
        }

        $descriptions = [];
        foreach (OperationType::resourceOperations() as $operation) {
            $value = $resource->describeOperation($operation);
            if ($value !== null) {
                $descriptions[$operation->value] = $value;
            }
        }

        return $descriptions;
    }

    private function buildRelation(Server $server, string $type, RelationInterface $relation, bool $ownerServesEndpoints = true): RelationMetadata
    {
        $persister = $this->persisters?->supportsType($type) === true ? $this->persisters->forType($type) : null;

        // Only a to-many relation has a related collection to paginate. Its page schema comes
        // from the paginator the related and relationship endpoints serve, so the document
        // can't drift from the runtime's relation -> related resource -> server default chain.
        $pageSchema = null;
        $alwaysCounts = false;
        if ($relation->isToMany()) {
            $relatedTypes = $relation->relatedTypes();
            $relatedResource = Polymorphism::isMonomorphic($relation)
                ? $this->types->resourceFor($server, $relatedTypes[0])
                : null;
            $paginator = $this->relationCriteria->paginatorFor($relation, $relatedResource, $server);
            $pageSchema = $paginator?->describePageSchema();
            $alwaysCounts = self::alwaysCounts($paginator);
        }

        return new RelationMetadata(
            $relation,
            $pageSchema,
            $this->includePaths->relatedPathsFor($server, $relation),
            $alwaysCounts,
            $ownerServesEndpoints,
            fn(): bool => $this->refusesForeignKeyDetachment($server, $relation) ?? self::canRefuseDetachment($persister, $type, $relation),
            fn(): bool => $this->canMissLinkage($persister, $type, $relation),
            fn(): bool => self::canRefuseMemberMove($server, $persister, $type, $relation),
        );
    }

    /**
     * Whether a write through `$relation` can meet a member that may not change parent: each
     * member has one parent, because the relation is written through a foreign key or the
     * persister reports its owners, and the related type's to-one back to the parent refuses
     * replacement outright or by a predicate.
     */
    private static function canRefuseMemberMove(Server $server, ?DataPersisterInterface $persister, string $type, RelationInterface $relation): bool
    {
        $singleParent = match (true) {
            ForeignKey::nameOf($relation) !== null => !RelationFillHook::declaredBy($relation),
            !$persister instanceof ReportsCurrentOwners, IdentifiedMorphMembers::identifies($relation) => false,
            $persister instanceof EloquentDataPersister => $persister->canMoveMembers($type, $relation),
            $persister instanceof InMemoryDataPersister => $relation instanceof HasOne || ($relation instanceof HasMany && !$relation instanceof BelongsToMany),
            default => true,
        };
        if (!$singleParent) {
            return false;
        }

        $inverse = MemberMoveRule::inverseOf($server, $type, $relation, $persister);

        // A to-one that can't say whether it has a predicate may have one.
        return $inverse !== null
            && (!$inverse->allowsReplace() || !$inverse instanceof ConditionalRelationInterface || $inverse->hasMutationPredicate(Mode::Replace));
    }

    /**
     * Whether a write through `$relation`'s foreign key can be refused for clearing a key its
     * storage requires, as the related type's persister reports it, or `null` when the relation
     * declares no foreign key.
     */
    private function refusesForeignKeyDetachment(Server $server, RelationInterface $relation): ?bool
    {
        if (ForeignKey::nameOf($relation) === null) {
            return null;
        }
        // A fill hook writes the relation, so its foreign key is never cleared by the writer.
        if (RelationFillHook::declaredBy($relation)) {
            return false;
        }

        $foreignKey = ForeignKey::of($relation, $server);
        $relatedType = $relation->relatedTypes()[0] ?? '';
        $writer = $this->persisters?->supportsType($relatedType) === true ? $this->persisters->forType($relatedType) : null;

        return $foreignKey === null || !$writer instanceof WritesForeignKeysInterface || $writer->requiresForeignKey($relatedType, $foreignKey);
    }

    /**
     * A persister that declares its write refusals answers for itself, and one that
     * doesn't may refuse.
     */
    private static function canRefuseDetachment(?DataPersisterInterface $persister, string $type, RelationInterface $relation): bool
    {
        if ($persister === null) {
            return false;
        }

        return !$persister instanceof DeclaresWriteRefusalsInterface || $persister->canRefuseDetachment($type, $relation);
    }

    /**
     * Linkage to a related type a provider serves is checked against it before the write.
     * Otherwise a persister that declares its write refusals answers for itself, and one
     * that doesn't may refuse.
     */
    private function canMissLinkage(?DataPersisterInterface $persister, string $type, RelationInterface $relation): bool
    {
        foreach ($relation->relatedTypes() as $relatedType) {
            if ($this->providers === null || $this->providers->supportsType($relatedType)) {
                return true;
            }
        }

        if ($persister === null) {
            return false;
        }

        return !$persister instanceof DeclaresWriteRefusalsInterface || $persister->canMissLinkage($type, $relation);
    }

    /**
     * Maps the descriptor's {@see Operation} value strings to core {@see OperationType}
     * (the two enums share backing values), dropping any unknown value and de-duplicating.
     *
     * @param list<string> $operations
     *
     * @return list<OperationType>
     */
    private function operations(array $operations): array
    {
        $mapped = [];
        foreach ($operations as $value) {
            $operation = Operation::tryFrom($value);
            if ($operation === null) {
                continue;
            }

            $type = OperationType::tryFrom($operation->value);
            if ($type !== null && !\in_array($type, $mapped, true)) {
                $mapped[] = $type;
            }
        }

        return $mapped;
    }

    /**
     * The subset of `$operations` the type secures — projected with the document security
     * requirement + a `401`, mirroring the bundle's expression-secured operations. An
     * operation is secured when it declares a Gate ability (`string`), is marked
     * documentation-only secured (`true`, external enforcement), OR the type declares a
     * dedicated `policy:` class (every exposed operation, minus any explicitly disabled with
     * `false`) — so a policy-secured type (the primary idiom) no longer projects as
     * unsecured.
     *
     * @param list<OperationType> $operations
     *
     * @return list<OperationType>
     */
    private function securedOperations(ResourceDescriptor $descriptor, array $operations): array
    {
        $policySecured = $descriptor->policy !== null;

        return $this->securityOperations(
            $descriptor,
            $operations,
            static fn(string|bool|null $value): bool => $policySecured
                ? $value !== false
                : (\is_string($value) || $value === true),
        );
    }

    /**
     * The operations the type declared **public** (the check disabled — `false` in the
     * ability map) — documented with an operation-level `security: []` and no 401,
     * overriding the document default.
     *
     * @param list<OperationType> $operations
     *
     * @return list<OperationType>
     */
    private function publicOperations(ResourceDescriptor $descriptor, array $operations): array
    {
        return $this->securityOperations($descriptor, $operations, static fn(string|bool|null $value): bool => $value === false);
    }

    /**
     * The exposed operations whose per-operation ability declaration matches `$matches`
     * — the projection of the descriptor's ability map onto {@see OperationType}. The
     * ability map is keyed by {@see Operation} case value, which equals the
     * {@see OperationType} value, so an operation maps directly.
     *
     * @param list<OperationType>              $operations
     * @param \Closure(string|bool|null): bool $matches
     *
     * @return list<OperationType>
     */
    private function securityOperations(ResourceDescriptor $descriptor, array $operations, \Closure $matches): array
    {
        $result = [];
        foreach ($operations as $operationType) {
            $value = $descriptor->abilities[$operationType->value] ?? null;
            if ($matches($value) && !\in_array($operationType, $result, true)) {
                $result[] = $operationType;
            }
        }

        return $result;
    }

    /**
     * The OpenAPI tag refs for a type: the explicit `#[AsJsonApiResource(tags: …)]` refs,
     * else the humanized-type default — the byte-compatible twin of the bundle's
     * `typeTags($explicit, $type)`.
     *
     * @param list<string> $explicit
     *
     * @return list<string>
     */
    private function typeTags(array $explicit, string $type): array
    {
        return $explicit !== [] ? $explicit : [$this->tagNames->defaultFor($type)];
    }

    /**
     * The document-root tag definitions: the config definitions (authoritative, in
     * config order) unioned with a name-only synthesized {@see Tag} for every tag a
     * type/action references but config did not define, in discovery order.
     *
     * @param list<TypeMetadataInterface> $types
     *
     * @return list<Tag>
     */
    private function tagDefinitions(ServerDocumentConfig $config, array $types): array
    {
        $definitions = [];
        $seen = [];
        foreach ($config->tagDefinitions as $tag) {
            if (!\in_array($tag->name, $seen, true)) {
                $definitions[] = $tag;
                $seen[] = $tag->name;
            }
        }

        foreach ($this->referencedTagNames($types) as $name) {
            if (!\in_array($name, $seen, true)) {
                $definitions[] = new Tag($name);
                $seen[] = $name;
            }
        }

        return $definitions;
    }

    /**
     * Every tag name referenced by a type or its actions, in discovery order (type
     * order, then per-type the type's tags, then each action's tags).
     *
     * @param list<TypeMetadataInterface> $types
     *
     * @return list<string>
     */
    private function referencedTagNames(array $types): array
    {
        $names = [];
        foreach ($types as $type) {
            foreach ($type->tags() as $name) {
                if (!\in_array($name, $names, true)) {
                    $names[] = $name;
                }
            }
            foreach ($type->actions() as $action) {
                foreach ($action->tags() as $name) {
                    if (!\in_array($name, $names, true)) {
                        $names[] = $name;
                    }
                }
            }
        }

        return $names;
    }

    /**
     * The {@see Id} field of `$resource`, or `null` when the resource is absent or
     * declares no id field.
     */
    private function idFieldFor(?\haddowg\JsonApi\Resource\AbstractResource $resource): ?Id
    {
        if ($resource === null) {
            return null;
        }

        foreach ($resource->allFields() as $field) {
            if ($field instanceof Id) {
                return $field;
            }
        }

        return null;
    }

    /**
     * @return list<\haddowg\JsonApi\OpenApi\Server>
     */
    private function defaultServers(string $serverName, Server $server): array
    {
        $baseUri = $server->baseUri();
        if ($baseUri !== '') {
            return [new \haddowg\JsonApi\OpenApi\Server($baseUri)];
        }

        return $this->prefixServers?->forServer($serverName) ?? [];
    }

    private function defaultTitle(string $serverName): string
    {
        return $serverName === ServerRegistry::DEFAULT_SERVER
            ? 'JSON:API'
            : \sprintf('JSON:API (%s)', $serverName);
    }
}
