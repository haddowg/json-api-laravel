<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Server;

use haddowg\JsonApi\Operation\OperationHandlerInterface;
use haddowg\JsonApi\Pagination\CursorPaginationProfile;
use haddowg\JsonApi\Pagination\PagePaginator;
use haddowg\JsonApi\Remote\RemoteTypeDescriptor;
use haddowg\JsonApi\Remote\TargetLoaderInterface;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\RelationAuthorizerInterface;
use haddowg\JsonApi\Schema\Error\ErrorMessageResolverInterface;
use haddowg\JsonApi\Schema\Profile\CountableProfile;
use haddowg\JsonApi\Schema\Profile\NestedFieldsetsProfile;
use haddowg\JsonApi\Schema\Profile\ProfileInterface;
use haddowg\JsonApi\Schema\Profile\RelationshipQueriesProfile;
use haddowg\JsonApi\Serializer\RelationshipCountInterface;
use haddowg\JsonApi\Serializer\RelationshipLinkageInterface;
use haddowg\JsonApi\Serializer\RelationshipLoadStateInterface;
use haddowg\JsonApi\Serializer\RelationshipPaginationInterface;
use haddowg\JsonApi\Serializer\ResourceLinkContributorInterface;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApiLaravel\Event\ServingEvent;
use Illuminate\Contracts\Events\Dispatcher;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Builds the immutable core {@see Server} for one declared server from that server's
 * resource class-strings (the subset of the discovered resources assigned to it),
 * registered through core's lazy container resolver so a resource can have real
 * constructor dependencies; its base URI + JSON:API version; the PSR-17 factories; the
 * server-wide default paginator (the built-in {@see PagePaginator} capped at the
 * configured `max_per_page`, or none when the cap is 0); the partitioned-page cap; the
 * include-depth cap and the strict-query-parameter toggle; the default output timezone; and
 * the read operation handler.
 *
 * It deliberately does NOT install core's PSR-15 middleware chain — the Laravel
 * integration drives the request lifecycle from the invokable controller, which calls
 * `Server::dispatch()`. It calls `withHandler()` so `dispatch()` has a handler (core
 * throws without one). The built Server is an immutable value, so it is memoized and
 * shared.
 *
 * The relationship seams, profiles, the serving/events bridge (a
 * `Server::withServing()` handler dispatching a {@see ServingEvent})
 * and the OAuth scope enforcer are all threaded here.
 */
final class ServerFactory
{
    /**
     * The JSON:API profiles registered by default: the four built-ins in
     * the canonical order the OpenAPI `jsonapi.profile` enum advertises them. The order is
     * significant — it is the byte-order the `jsonapi.profile` enum
     * is generated in — and MUST match the Symfony bundle's default for cross-adapter
     * byte-parity (`composer byte-compat`). `jsonapi.profiles` overrides or trims it.
     *
     * @var list<class-string<ProfileInterface>>
     */
    public const array DEFAULT_PROFILES = [
        CursorPaginationProfile::class,
        CountableProfile::class,
        RelationshipQueriesProfile::class,
        NestedFieldsetsProfile::class,
    ];

    private ?Server $server = null;

    /**
     * @param \Closure(class-string): object                                                        $resolver              the container resolver core builds registered resources through
     * @param list<class-string<AbstractResource>>                                                  $resourceClasses       this server's resource class-strings
     * @param array<string, class-string<\haddowg\JsonApi\Serializer\SerializerInterface>> $standaloneSerializers this server's standalone serializers, keyed by JSON:API type (no resource)
     * @param array<string, class-string<\haddowg\JsonApi\Hydrator\HydratorInterface>>     $standaloneHydrators   this server's standalone hydrators, keyed by JSON:API type (the decoupled write half)
     * @param array<class-string<AbstractResource>, class-string<\haddowg\JsonApi\Serializer\SerializerInterface>> $serializerOverrides per-resource serializer overrides keyed by resource class
     * @param array<class-string<AbstractResource>, class-string<\haddowg\JsonApi\Hydrator\HydratorInterface>>     $hydratorOverrides   per-resource hydrator overrides keyed by resource class
     * @param list<ProfileInterface>                                                                                $profiles            the JSON:API profiles this server registers, in order (`jsonapi.profiles`; default {@see self::DEFAULT_PROFILES})
     * @param list<string>                                                                                          $relatedOnlyTypes    the types this server serves only as related, included or action input types
     * @param list<RemoteTypeDescriptor>                                                                            $remoteTypes         the types another server owns that this server renders
     */
    public function __construct(
        private readonly ResponseFactoryInterface $responseFactory,
        private readonly StreamFactoryInterface $streamFactory,
        private readonly OperationHandlerInterface $handler,
        private readonly \Closure $resolver,
        private readonly array $resourceClasses = [],
        private readonly string $baseUri = '',
        private readonly string $version = '1.1',
        private readonly int $maxPerPage = PagePaginator::DEFAULT_MAX_PER_PAGE,
        private readonly int $maxIncludeDepth = 0,
        private readonly bool $strictQueryParameters = true,
        // The per-request `?withCount` count seam holder, threaded into the memoized Server
        // once; the handler swaps its batched backing in on each read. Null leaves the count
        // seam unwired (core omits `meta.total`).
        private readonly ?RelationshipCountInterface $relationshipCount = null,
        // The storage-aware load-state predicate (the Eloquent reference wires one; the
        // in-memory witness leaves it null, so every relation is treated as loaded and
        // renders linkage data eagerly — the standalone default).
        private readonly ?RelationshipLoadStateInterface $relationshipLoadState = null,
        // The per-request Relationship Queries profile seam holders (the pagination + linkage
        // twins of the count holder), threaded into the memoized Server once; the handler swaps
        // each read's windowed backing in and clears them otherwise. Null leaves the profile
        // seams unwired (core emits no relationship pagination links and reads linkage off the
        // model — the profile-not-negotiated default).
        private readonly ?RelationshipPaginationInterface $relationshipPagination = null,
        private readonly ?RelationshipLinkageInterface $relationshipLinkage = null,
        // The out-of-band resource-link contributor: a per-server
        // ActionLinkContributor merges each `asLink` custom action's URL onto its mount
        // type's resources. Null leaves resource links exactly as the author's getLinks()
        // + the convention self link produce (the no-asLink-actions default).
        private readonly ?ResourceLinkContributorInterface $resourceLinkContributor = null,
        // The lifecycle-event dispatcher + this server's name, threaded so `create()`
        // installs a `Server::withServing()` handler that turns core's request-wide
        // `serving` seam into a package {@see ServingEvent}. Null
        // dispatcher leaves the serving seam unwired.
        private readonly ?Dispatcher $dispatcher = null,
        private readonly string $serverName = 'default',
        // Standalone serializers (no resource), keyed by JSON:API type — registered
        // through core's registerSerializerHydrator() after the resources, as
        // the bundle registers them. Serialize-only unless the type's
        // operation allow-list opens read endpoints (charts/countries do).
        private readonly array $standaloneSerializers = [],
        // Standalone hydrators (no resource), keyed by JSON:API type — the decoupled
        // write half of the same registration: core needs a type's serializer/hydrator
        // pair registered TOGETHER (a second registration for the type throws), so the
        // hydrator rides the same registerSerializerHydrator() call as its serializer
        // (or registers alone for a hydrator-only type).
        private readonly array $standaloneHydrators = [],
        // Per-resource serializer/hydrator overrides, keyed by resource
        // class-string — threaded into core's register() so the overridden concern wins
        // while the other stays field-driven; core resolves the override class through
        // the same container resolver the resource itself is built with.
        private readonly array $serializerOverrides = [],
        private readonly array $hydratorOverrides = [],
        // The JSON:API profiles this server registers, in registration order,
        // data-driven from `jsonapi.profiles` (default {@see self::DEFAULT_PROFILES} — the
        // four built-ins in canonical order). Registration makes the server recognize a
        // profile (advertises its URI when negotiated, or for Nested Fieldsets when a request
        // narrows an attribute, parses its opt-in query family only
        // under negotiation) and gates the profile's OpenAPI output.
        private readonly array $profiles = [],
        // The error-message resolver: localizes/overrides every error's
        // title/detail per its stable code through the Laravel translator. Null renders
        // core's inline English copy, byte-identical to today.
        private readonly ?ErrorMessageResolverInterface $errorMessageResolver = null,
        // The zone every DateTime attribute renders in unless the field sets its own
        // (`output_timezone`, already validated by OutputTimezoneConfig). Null converts nothing.
        private readonly ?string $outputTimezone = null,
        // Whether built links render as link objects, which carry a `describedby`
        // (`link_objects`, a server's own or the global one); false renders strings.
        private readonly bool $linkObjects = true,
        // Decides per parent whether a rendered relationship carries its data, and whether a
        // flattened `on()` write may land on its related row. Null asks nothing.
        private readonly ?RelationAuthorizerInterface $relationAuthorizer = null,
        // Records the built server under its name, so a dispatch that carries no request
        // server still authorizes against this server's resources.
        private readonly ?ServerNames $serverNames = null,
        // Whether a write body that sends a read-only attribute is refused with a `403`
        // (`reject_read_only_attributes`); false ignores such attributes.
        private readonly bool $rejectReadOnlyAttributes = false,
        // Builds the scope enforcer for this server, or null when the app grants no scopes.
        // It is called once the unenforced server is memoized, because resolving the scope
        // table builds this server's metadata, which reads the server back.
        private readonly ?\Closure $scopeEnforcer = null,
        private readonly array $relatedOnlyTypes = [],
        // The most values one partitioned page may ask for (`pagination.max_partitions`).
        private readonly int $maxPagePartitions = Server::DEFAULT_MAX_PAGE_PARTITIONS,
        // The types another server owns that this one renders, and the loader of their
        // relations' targets an owner's answer didn't include. Empty when it has none.
        private readonly array $remoteTypes = [],
        private readonly ?TargetLoaderInterface $remoteTargetLoader = null,
    ) {}

    /**
     * The configured, memoized Server for this server's API surface.
     */
    public function create(): Server
    {
        if ($this->server !== null) {
            return $this->server;
        }

        $server = Server::make()
            ->withBaseUri($this->baseUri)
            ->withVersion($this->version)
            ->withPsr17($this->responseFactory, $this->streamFactory)
            ->withDefaultPaginator($this->maxPerPage > 0 ? PagePaginator::make()->withMaxPerPage($this->maxPerPage) : null)
            ->withMaxIncludeDepth($this->maxIncludeDepth > 0 ? $this->maxIncludeDepth : null)
            ->withMaxPagePartitions($this->maxPagePartitions)
            ->withStrictQueryParameters($this->strictQueryParameters)
            ->withOutputTimezone($this->outputTimezone)
            ->withLinkObjects($this->linkObjects)
            ->withReadOnlyAttributesRejected($this->rejectReadOnlyAttributes)
            ->withRelationshipCount($this->relationshipCount)
            ->withRelationshipLoadState($this->relationshipLoadState)
            ->withRelationshipPagination($this->relationshipPagination)
            ->withRelationshipLinkage($this->relationshipLinkage)
            ->withResourceLinkContributor($this->resourceLinkContributor)
            // Related-only types serve no endpoint of their own, so core renders no
            // link to one on their resources or relationship objects.
            ->withRelatedOnlyTypes(...$this->relatedOnlyTypes)
            ->withRelationAuthorizer($this->relationAuthorizer)
            // Localizes/overrides each error's title/detail per its stable code through
            // the Laravel translator; null renders core's inline English copy.
            ->withErrorMessageResolver($this->errorMessageResolver)
            ->withContainer($this->resolver);

        // Register the server's JSON:API profiles, data-driven from `jsonapi.profiles`
        // (default {@see self::DEFAULT_PROFILES} — the four built-ins in
        // canonical order). Registration order is the order the OpenAPI `jsonapi.profile`
        // enum advertises them, so it is stable across framework adapters;
        // a profile's opt-in query family is parsed only when a client negotiates its URI.
        foreach ($this->profiles as $profile) {
            $server = $server->withProfile($profile);
        }

        // A resource registers with its optional serializer/hydrator overrides: the overridden
        // concern is served through the hand-written class while
        // the other stays field-driven — core's registry resolves both the resource and
        // the override through the container resolver above.
        foreach ($this->resourceClasses as $resourceClass) {
            $server = $server->register(
                $resourceClass,
                $this->serializerOverrides[$resourceClass] ?? null,
                $this->hydratorOverrides[$resourceClass] ?? null,
            );
        }

        // Standalone serializer/hydrator capabilities:
        // a type registered with no resource. Core stores the pair; serializerFor() /
        // hydratorFor() resolve the services through the same container resolver, so the
        // read AND write pipelines drive it exactly as a resource-backed type. Registered
        // after the resources (a standalone registration is the resource-less path), and
        // registered as a PAIR per type — core rejects a second registration for a type,
        // so a serializer and hydrator of the same type must arrive in one call. A
        // hydrator-only type registers too (write-shape only, e.g. a custom action's
        // decoupled inputType); it exposes no endpoints of its own.
        foreach ($this->standaloneTypes() as $type) {
            $server = $server->registerSerializerHydrator(
                $type,
                $this->standaloneSerializers[$type] ?? null,
                $this->standaloneHydrators[$type] ?? null,
            );
        }

        // Types another server owns, rendered here and read from their owner.
        foreach ($this->remoteTypes as $descriptor) {
            $server = $server->withRemoteType($descriptor);
        }
        if ($this->remoteTypes !== []) {
            $server = $server->withRemoteTargetLoader($this->remoteTargetLoader);
        }

        // The serving bridge: one core `serving` handler that turns
        // core's server-level seam (fired once per request inside `Server::dispatch()`,
        // core's docs/server.md) into a package {@see ServingEvent}. A ServingEvent listener that
        // throws a JsonApiException aborts — the throw propagates out of the closure →
        // out of `dispatch()` → the route-scoped exception renderer. Wired only when a
        // dispatcher is present.
        if ($this->dispatcher !== null) {
            $dispatcher = $this->dispatcher;
            $serverName = $this->serverName;
            $server = $server->withServing(
                static function (JsonApiRequestInterface $request) use ($dispatcher, $serverName): void {
                    $dispatcher->dispatch(new ServingEvent($request, $serverName));
                },
            );
        }

        $this->server = $server->withHandler($this->handler);

        if ($this->scopeEnforcer !== null) {
            try {
                $this->server = $this->server->withScopeEnforcement(($this->scopeEnforcer)());
            } catch (\Throwable $throwable) {
                // Never leave the unenforced server memoized for the next caller.
                $this->server = null;

                throw $throwable;
            }
        }

        $this->serverNames?->register($this->server, $this->serverName);

        return $this->server;
    }

    /**
     * The distinct types declared by a standalone serializer and/or hydrator.
     *
     * @return list<string>
     */
    private function standaloneTypes(): array
    {
        return \array_values(\array_unique([
            ...\array_keys($this->standaloneSerializers),
            ...\array_keys($this->standaloneHydrators),
        ]));
    }
}
