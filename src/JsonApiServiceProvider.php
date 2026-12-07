<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel;

use haddowg\JsonApi\Catalog\OperationCatalog;
use haddowg\JsonApi\Catalog\OperationSecuritySourceInterface;
use haddowg\JsonApi\Catalog\SecurityEvaluatorInterface;
use haddowg\JsonApi\OpenApi\Metadata\ServerMetadataInterface;
use haddowg\JsonApi\OpenApi\Serve\ServeArtifactCodec;
use haddowg\JsonApi\Remote\RemoteTransportInterface;
use haddowg\JsonApi\Scope\ExactScopeMatcher;
use haddowg\JsonApi\Scope\GrantedScopesProviderInterface;
use haddowg\JsonApi\Scope\OperationScopeResolverInterface;
use haddowg\JsonApi\Scope\ScopeCatalogInterface;
use haddowg\JsonApi\Scope\ScopeChecker;
use haddowg\JsonApi\Scope\ScopeEnforcer;
use haddowg\JsonApi\Scope\ScopeMatcherInterface;
use haddowg\JsonApi\Serializer\RelationshipLoadStateInterface;
use haddowg\JsonApi\Serializer\ResourceLinkContributorInterface;
use haddowg\JsonApi\Validation\SchemaValueValidator;
use haddowg\JsonApiLaravel\Action\ActionHandlerInterface;
use haddowg\JsonApiLaravel\Action\ActionInvoker;
use haddowg\JsonApiLaravel\Action\ActionLinkContributor;
use haddowg\JsonApiLaravel\Action\ActionRegistry;
use haddowg\JsonApiLaravel\Authorization\Authorizer;
use haddowg\JsonApiLaravel\Authorization\GuardedTypes;
use haddowg\JsonApiLaravel\Authorization\OperationSecurityFacts;
use haddowg\JsonApiLaravel\Authorization\RelationAuthorizer;
use haddowg\JsonApiLaravel\Authorization\ResourceAuthorization;
use haddowg\JsonApiLaravel\Authorization\ViewableRows;
use haddowg\JsonApiLaravel\Catalog\GateSecurityEvaluator;
use haddowg\JsonApiLaravel\Catalog\OperationSecuritySource;
use haddowg\JsonApiLaravel\Console\ClearCommand;
use haddowg\JsonApiLaravel\Console\JsonSchemaExportCommand;
use haddowg\JsonApiLaravel\Console\OpenApiExportCommand;
use haddowg\JsonApiLaravel\Console\OptimizeCommand;
use haddowg\JsonApiLaravel\DataPersister\AfterCommit;
use haddowg\JsonApiLaravel\DataPersister\DataPersisterInterface;
use haddowg\JsonApiLaravel\DataPersister\DataPersisterRegistry;
use haddowg\JsonApiLaravel\DataPersister\Eloquent\EloquentDataPersister;
use haddowg\JsonApiLaravel\DataPersister\WriteTransactionContext;
use haddowg\JsonApiLaravel\DataProvider\DataProviderInterface;
use haddowg\JsonApiLaravel\DataProvider\DataProviderRegistry;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider;
use haddowg\JsonApiLaravel\DataProvider\ForeignKeyReads;
use haddowg\JsonApiLaravel\DataProvider\IdentifiedMorphMembers;
use haddowg\JsonApiLaravel\DataProvider\IdentifiedMorphTargets;
use haddowg\JsonApiLaravel\DataProvider\InMemorySnapshotCoordinator;
use haddowg\JsonApiLaravel\DataProvider\RelatedIncludeBatcher;
use haddowg\JsonApiLaravel\DataProvider\RelationCountBatcher;
use haddowg\JsonApiLaravel\DataProvider\RelationCriteriaFactory;
use haddowg\JsonApiLaravel\DataProvider\RelationshipWindowBatcher;
use haddowg\JsonApiLaravel\DataProvider\RemoteDataProvider;
use haddowg\JsonApiLaravel\DataProvider\ScopedPolymorphicMembers;
use haddowg\JsonApiLaravel\DataProvider\ScopedToOneTargets;
use haddowg\JsonApiLaravel\Discovery\Discovery;
use haddowg\JsonApiLaravel\Discovery\DiscoveryScanner;
use haddowg\JsonApiLaravel\Eloquent\ModelMapResolver;
use haddowg\JsonApiLaravel\EventListener\RelationshipSegmentListener;
use haddowg\JsonApiLaravel\EventListener\ResourceHookSubscriber;
use haddowg\JsonApiLaravel\Exception\ExceptionMapperInterface;
use haddowg\JsonApiLaravel\Exception\JsonApiExceptionRenderer;
use haddowg\JsonApiLaravel\Federation\CaptureFederationContext;
use haddowg\JsonApiLaravel\Federation\FederationConfig;
use haddowg\JsonApiLaravel\Federation\FederationContextHolder;
use haddowg\JsonApiLaravel\Federation\RemoteTargetLoader;
use haddowg\JsonApiLaravel\Federation\RemoteTypeRegistry;
use haddowg\JsonApiLaravel\Http\JsonApiController;
use haddowg\JsonApiLaravel\Http\JsonSchemaController;
use haddowg\JsonApiLaravel\Http\OpenApiController;
use haddowg\JsonApiLaravel\Http\OpenApiYamlController;
use haddowg\JsonApiLaravel\Http\ResponseHeaderDefaultsConfig;
use haddowg\JsonApiLaravel\Http\ResponseHeadersRegistry;
use haddowg\JsonApiLaravel\OpenApi\ArtifactStore;
use haddowg\JsonApiLaravel\OpenApi\Config\ExamplesConfig;
use haddowg\JsonApiLaravel\OpenApi\Config\OpenApiConfig;
use haddowg\JsonApiLaravel\OpenApi\Config\OpenApiConfigResolver;
use haddowg\JsonApiLaravel\OpenApi\Config\OpenApiUiConfig;
use haddowg\JsonApiLaravel\OpenApi\DescribedByResolverProvider;
use haddowg\JsonApiLaravel\OpenApi\DocumentFactory;
use haddowg\JsonApiLaravel\OpenApi\DocumentRouteLocator;
use haddowg\JsonApiLaravel\OpenApi\DocumentRouteWarmer;
use haddowg\JsonApiLaravel\OpenApi\DocumentUrlProvider;
use haddowg\JsonApiLaravel\OpenApi\DocumentWarmer;
use haddowg\JsonApiLaravel\OpenApi\JsonSchemaFactory;
use haddowg\JsonApiLaravel\OpenApi\Metadata\ActionMetadataProviderInterface;
use haddowg\JsonApiLaravel\OpenApi\Metadata\IncludePathResolver;
use haddowg\JsonApiLaravel\OpenApi\Metadata\MetadataSource;
use haddowg\JsonApiLaravel\OpenApi\Metadata\PrefixServers;
use haddowg\JsonApiLaravel\OpenApi\Metadata\TagNameResolver;
use haddowg\JsonApiLaravel\OpenApi\OpenApiDocumentUrls;
use haddowg\JsonApiLaravel\Operation\CrudOperationHandler;
use haddowg\JsonApiLaravel\Operation\DocumentMetaResolver;
use haddowg\JsonApiLaravel\Operation\RequestMetaResolver;
use haddowg\JsonApiLaravel\Operation\TargetResolver;
use haddowg\JsonApiLaravel\Routing\JsonApiRoute;
use haddowg\JsonApiLaravel\Routing\OpenApiRouteRegistrar;
use haddowg\JsonApiLaravel\Routing\RouteRegistrar;
use haddowg\JsonApiLaravel\Scope\ScopeTables;
use haddowg\JsonApiLaravel\Serializer\ProviderReadLoadState;
use haddowg\JsonApiLaravel\Serializer\RequestScopedRelationshipCount;
use haddowg\JsonApiLaravel\Serializer\RequestScopedRelationshipLinkage;
use haddowg\JsonApiLaravel\Serializer\RequestScopedRelationshipPagination;
use haddowg\JsonApiLaravel\Server\IdEncoderResolver;
use haddowg\JsonApiLaravel\Server\LinkObjectsConfig;
use haddowg\JsonApiLaravel\Server\OutputTimezoneConfig;
use haddowg\JsonApiLaravel\Server\PerServerInstances;
use haddowg\JsonApiLaravel\Server\ReadOnlyAttributesConfig;
use haddowg\JsonApiLaravel\Server\ServableResourceWarmer;
use haddowg\JsonApiLaravel\Server\ServerFactory;
use haddowg\JsonApiLaravel\Server\ServerNames;
use haddowg\JsonApiLaravel\Server\ServerRegistry;
use haddowg\JsonApiLaravel\Server\TypeMetadataResolver;
use haddowg\JsonApiLaravel\Validation\ConstraintTranslator;
use haddowg\JsonApiLaravel\Validation\ConstraintTranslatorInterface;
use haddowg\JsonApiLaravel\Validation\FilterValueValidator;
use haddowg\JsonApiLaravel\Validation\JsonPointerBuilder;
use haddowg\JsonApiLaravel\Validation\ResourceValidator;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\CachesRoutes;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;
use Illuminate\Routing\Events\RouteMatched;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\Yaml\Yaml;

/**
 * The package service provider (auto-discovered via `extra.laravel.providers`). It
 * registers configuration, the discovery scanner, the provider/persister registries,
 * the per-server core {@see \haddowg\JsonApi\Server\Server} assembly, the invokable
 * controller's collaborators, the route-scoped exception renderer, and — in `boot()` —
 * the automatic route registration, the `Route::jsonApi()` macro, and the exception
 * renderable hookup. It also publishes the config file.
 */
final class JsonApiServiceProvider extends ServiceProvider
{
    /**
     * The container tag a {@see ConstraintTranslatorInterface} binding can carry to join
     * the always-on validation bridge's extension point (alongside `JsonApi::constraintTranslator()`
     * and discovery scanning).
     */
    public const string CONSTRAINT_TRANSLATOR_TAG = 'jsonapi.constraint_translator';

    /**
     * The container tag an {@see \haddowg\JsonApiLaravel\OpenApi\OpenApiFactoryInterface}
     * binding carries to join the OpenAPI document decorator chain. Decorators are applied in
     * **registration order**, so a later-registered decorator refines an earlier one and gets
     * the final word (Laravel's `tagged()` carries no priority — later binding wins). Bind +
     * tag a decorator to mutate the projected document wholesale.
     */
    public const string OPENAPI_FACTORY_TAG = 'jsonapi.openapi_factory';

    /**
     * The container tag an {@see \haddowg\JsonApiLaravel\OpenApi\OpenApiServeDecoratorInterface}
     * binding carries to run on every served `docs.json`, with the request.
     * Decorators run in registration order, like {@see self::OPENAPI_FACTORY_TAG}. The CLI
     * export and the static `public_path` files never run them.
     */
    public const string OPENAPI_SERVE_DECORATOR_TAG = 'jsonapi.openapi_serve_decorator';

    /**
     * The container tag a {@see \haddowg\JsonApiLaravel\OpenApi\JsonSchemaServeDecoratorInterface}
     * binding carries: the `schemas.json` counterpart of
     * {@see self::OPENAPI_SERVE_DECORATOR_TAG}.
     */
    public const string JSON_SCHEMA_SERVE_DECORATOR_TAG = 'jsonapi.json_schema_serve_decorator';

    /**
     * The container tag a {@see \haddowg\JsonApi\Exception\ErrorCatalogSourceInterface}
     * binding carries to join the OpenAPI error catalogue after the discovered errors, in
     * registration order. Tag a {@see \haddowg\JsonApi\Exception\ScopedErrorSource} to offer
     * an error only on the operations that raise it, or a
     * {@see \haddowg\JsonApi\Exception\ClassListErrorSource} to catalogue classes no scan reaches.
     */
    public const string ERROR_SOURCE_TAG = 'jsonapi.error_source';

    /**
     * The container tag an {@see \haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentFilterArmInterface}
     * binding carries to join the auto-registered reference Eloquent provider —
     * the push-down seam for a custom `FilterInterface` without hand-wiring the provider.
     */
    public const string ELOQUENT_FILTER_ARM_TAG = 'jsonapi.eloquent.filter_arm';

    /**
     * The container tag an {@see \haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentSortArmInterface}
     * binding carries to join the auto-registered reference Eloquent provider.
     */
    public const string ELOQUENT_SORT_ARM_TAG = 'jsonapi.eloquent.sort_arm';

    /**
     * The priority the auto-registered reference Eloquent pair joins the registries at:
     * below the documented explicit-wiring floor (`-128`), so ANY hand
     * registration — an application provider at the default `0`, or the reference pair
     * wired by hand at `-128` (docs/eloquent.md) — shadows the auto pair for the types
     * it `supports()`.
     */
    public const int ELOQUENT_AUTO_PRIORITY = -256;

    /**
     * The priority the remote data provider joins the provider registry at, ahead of every
     * application provider: it claims a type only for the server that registers it as remote.
     */
    public const int REMOTE_PROVIDER_PRIORITY = 1024;

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/jsonapi.php', 'jsonapi');

        $this->app->singleton(JsonApiManager::class);

        $this->registerPsrBridge();
        $this->registerDiscovery();
        $this->registerRegistries();
        $this->registerFederation();
        $this->registerValidation();
        $this->registerAuthorization();
        $this->registerRelationships();
        $this->registerActions();
        $this->registerAtomic();
        $this->registerResponseHeaders();
        $this->registerServers();
        $this->registerScopes();
        $this->registerOpenApi();

        $this->app->singleton(TargetResolver::class);
        $this->app->singleton(CrudOperationHandler::class);

        $this->registerExceptionRenderer();

        $this->app->singleton(RouteRegistrar::class, static function (Container $app): RouteRegistrar {
            /** @var array<string, array{prefix?: string, middleware?: list<string>|string, domain?: string|null, route_defaults?: array<string, string>, base_uri?: string|null, output_timezone?: string|null}> $servers */
            $servers = config('jsonapi.servers', []);
            /** @var bool $atomicEnabled */
            $atomicEnabled = config('jsonapi.atomic_operations.enabled', false);
            /** @var string $atomicPath */
            $atomicPath = config('jsonapi.atomic_operations.path', '/operations');

            // Resolves a resource class to its Id field's declared route pattern:
            // the resource is constructed via the container (the same lazy
            // resolver core uses) purely to read `fields()` — never the full Server, so route
            // registration stays cheap. Resilient: any construction failure degrades to the
            // single-segment default rather than breaking routing.
            $idPatternResolver = static function (string $class) use ($app): ?string {
                try {
                    $resource = $app->make($class);
                    if (!$resource instanceof \haddowg\JsonApi\Resource\AbstractResource) {
                        return null;
                    }
                    foreach ($resource->allFields() as $field) {
                        if ($field instanceof \haddowg\JsonApi\Resource\Field\Id) {
                            return $field->routePattern();
                        }
                    }

                    return null;
                } catch (\Throwable) {
                    return null;
                }
            };

            // Resolves a resource class to its filter keys, so a collection action listing a
            // filter its type lacks fails the boot. A resource that cannot be built here is
            // left to the optimize check and the OpenAPI projection.
            $filterKeysResolver = static function (string $class) use ($app): ?array {
                try {
                    $resource = $app->make($class);
                    if (!$resource instanceof \haddowg\JsonApi\Resource\AbstractResource) {
                        return null;
                    }

                    return \array_map(static fn(\haddowg\JsonApi\Resource\Filter\FilterInterface $filter): string => $filter->key(), $resource->allFilters());
                } catch (\Throwable) {
                    return null;
                }
            };

            // Checks every to-many read order a server's resources declare against the sorts
            // each relation accepts, checks the keys each withoutFilterDefaults() names, and
            // resolves every declared filter's traversal path and every sort declared with
            // `->through()`, so a typo'd default, a polymorphic filter leaf or a sort through a
            // to-many fails the boot. The resources resolve lazily through a
            // bare core server, not the configured one, keeping registration cheap; one that
            // cannot be built here is left to the optimize check.
            $relationOrderGuard = static function (string $server) use ($app): void {
                /** @var Discovery $discovery */
                $discovery = $app->make(Discovery::class);
                $registry = \haddowg\JsonApi\Server\Server::make()->withContainer(static fn(string $class): object => $app->make($class));
                $types = [];
                foreach ($discovery->resourcesFor($server) as $descriptor) {
                    if ($descriptor->type !== '' && !$registry->hasSerializerFor($descriptor->type)) {
                        $registry = $registry->register($descriptor->class, $descriptor->serializer, $descriptor->hydrator);
                        $types[] = $descriptor->type;
                    }
                }

                $guard = new \haddowg\JsonApiLaravel\Server\RelationOrderGuard(static function () use ($app): DataProviderRegistry {
                    $providers = $app->make(DataProviderRegistry::class);
                    \assert($providers instanceof DataProviderRegistry);

                    return $providers;
                });
                $foreignKeys = new \haddowg\JsonApiLaravel\Server\ForeignKeyGuard(
                    static function () use ($app): DataProviderRegistry {
                        $providers = $app->make(DataProviderRegistry::class);
                        \assert($providers instanceof DataProviderRegistry);

                        return $providers;
                    },
                    static function () use ($app): ?DataPersisterRegistry {
                        $persisters = $app->bound(DataPersisterRegistry::class) ? $app->make(DataPersisterRegistry::class) : null;

                        return $persisters instanceof DataPersisterRegistry ? $persisters : null;
                    },
                );
                $pivotSides = new \haddowg\JsonApiLaravel\Server\PivotSideGuard(static function () use ($app): DataProviderRegistry {
                    $providers = $app->make(DataProviderRegistry::class);
                    \assert($providers instanceof DataProviderRegistry);

                    return $providers;
                });
                $pivotStorage = new \haddowg\JsonApiLaravel\Server\PivotStorageGuard(static function () use ($app): DataProviderRegistry {
                    $providers = $app->make(DataProviderRegistry::class);
                    \assert($providers instanceof DataProviderRegistry);

                    return $providers;
                });
                // Built only when a path goes on past a pivot row.
                $pivotRows = new \haddowg\JsonApiLaravel\DataProvider\PivotRowRelationRouter(static function () use ($app): DataProviderRegistry {
                    $providers = $app->make(DataProviderRegistry::class);
                    \assert($providers instanceof DataProviderRegistry);

                    return $providers;
                });
                foreach ($types as $type) {
                    try {
                        $resource = $registry->resourceFor($type);
                    } catch (\Throwable) {
                        continue;
                    }
                    $guard->check($registry, $type, $resource);
                    $foreignKeys->check($registry, $type, $resource, unkeyed: false);
                    $pivotSides->check($type, $resource);
                    $pivotStorage->check($type, $resource);
                    (new \haddowg\JsonApi\Serializer\RelationFilterDefaultsValidator($registry))->validate($type, $resource);
                    \haddowg\JsonApiLaravel\Server\FilterPathGuard::check($registry, $resource, pivotRows: $pivotRows);
                    \haddowg\JsonApiLaravel\Server\ThroughPathGuard::assertSortsResolve($registry, $server, $resource, $pivotRows);
                    DocumentMetaResolver::assertDeclared($resource, $type, DocumentMetaResolver::deleteResponses($discovery, $server, $type));
                    RequestMetaResolver::assertDeclared($resource, $resource, $type, RequestMetaResolver::relationsOf($resource));
                }

                // A composed type declares its documents' meta on its serializer, its request
                // meta on its hydrator, and an action's handler per status and method, so a
                // misdeclaration fails the boot too.
                foreach ($discovery->serializersFor($server) as $descriptor) {
                    if (\is_a($descriptor->class, \haddowg\JsonApi\Serializer\DeclaresDocumentMetaInterface::class, true)) {
                        $serializer = $app->make($descriptor->class);
                        \assert(\is_object($serializer));
                        DocumentMetaResolver::assertDeclared($serializer, $descriptor->type, []);
                    }
                    if (RequestMetaResolver::declaresMeta($descriptor->class)) {
                        $serializer = $app->make($descriptor->class);
                        \assert(\is_object($serializer));
                        RequestMetaResolver::assertDeclared(null, $serializer, $descriptor->type, []);
                    }
                }
                foreach ($discovery->hydratorsFor($server) as $descriptor) {
                    if (RequestMetaResolver::declaresMeta($descriptor->class)) {
                        $hydrator = $app->make($descriptor->class);
                        \assert(\is_object($hydrator));
                        RequestMetaResolver::assertDeclared($hydrator, null, $descriptor->type, []);
                    }
                }
                $actions = $app->make(ActionRegistry::class);
                \assert($actions instanceof ActionRegistry);
                foreach ($actions->forServer($server) as $action) {
                    $actions->declaredResponsesFor($action);
                    $handler = $actions->requestMetaFor($action);
                    if ($handler !== null) {
                        RequestMetaResolver::assertActionDeclared($handler, $action);
                    }
                }
            };

            // Every JSON:API route captures the headers a remote read forwards once a server
            // registers a remote type.
            $middleware = config('jsonapi.federation.remote_types', []) !== [] ? [CaptureFederationContext::class] : [];

            return new RouteRegistrar($app->make(Discovery::class), $servers, $atomicEnabled, $atomicPath, $idPatternResolver, $filterKeysResolver, $relationOrderGuard, $middleware);
        });
    }

    /**
     * Binds the custom-actions subsystem: the {@see ActionRegistry}
     * (descriptors from the cacheable discovery snapshot + a container handler-resolver +
     * the tag resolver), aliased to the {@see ActionMetadataProviderInterface} the OpenAPI
     * {@see MetadataSource} reads a type's actions through, and the {@see ActionInvoker} the
     * {@see CrudOperationHandler}'s {@see \haddowg\JsonApi\Operation\CustomActionOperation}
     * arm delegates to.
     */
    private function registerActions(): void
    {
        $this->app->singleton(ActionRegistry::class, static function (Container $app): ActionRegistry {
            /** @var Discovery $discovery */
            $discovery = $app->make(Discovery::class);

            $resolver = static function (string $class) use ($app): ActionHandlerInterface {
                $handler = $app->make($class);
                \assert($handler instanceof ActionHandlerInterface);

                return $handler;
            };

            // The explicit OpenAPI tags each mount type declares, so an action with no tags of
            // its own inherits the mount type's tags before the humanized default (bundle parity).
            // Keyed by server, then type, so an action inherits the tags of the class its own
            // server exposes the type through.
            $typeTags = [];
            foreach ($discovery->resources() as $descriptor) {
                if ($descriptor->tags !== []) {
                    foreach ($descriptor->servers as $server) {
                        $typeTags[$server][$descriptor->type] = $descriptor->tags;
                    }
                }
            }

            return new ActionRegistry($discovery->actions(), $resolver, $app->make(TagNameResolver::class), [], $typeTags);
        });

        // The OpenAPI metadata source reads a type's actions through this interface; the
        // registry IS the provider (the "A stubs actions() first, B fills it" handoff).
        $this->app->alias(ActionRegistry::class, ActionMetadataProviderInterface::class);

        $this->app->singleton(ActionInvoker::class);
    }

    /**
     * Binds the Atomic Operations collaborators.
     *
     * The deferred-hook {@see WriteTransactionContext} is a **singleton**: its only consumer,
     * the singleton {@see CrudOperationHandler}, captures it at first construction, so a
     * `scoped()` binding would silently mint per-request instances the handler never uses
     * (and leave any other resolver observing a different instance than the handler's). A
     * singleton makes the binding honest — one instance everywhere — and cross-batch
     * cleanliness rests on the executor's always-run {@see WriteTransactionContext::deactivate()}
     * (in a `finally` on both the commit and rollback paths), and the handler resets a context it
     * finds active at the start of a dispatch outside a batch, as it clears its other
     * per-request state there.
     *
     * {@see AfterCommit} is a singleton for the same reason: the handler, the action invoker
     * and any persister capture it at construction. Each write closes its scope whether it commits or
     * throws, and the handler resets it at the start of each outermost dispatch.
     *
     * The cross-store {@see InMemorySnapshotCoordinator} stays `scoped()` (the reference
     * in-memory witness's per-request snapshot holder). The
     * {@see \haddowg\JsonApiLaravel\Atomic\AtomicLoopBackend} is built per-batch by the
     * handler, so nothing else is bound here.
     */
    private function registerAtomic(): void
    {
        $this->app->singleton(WriteTransactionContext::class);
        $this->app->singleton(AfterCommit::class);
        $this->app->scoped(InMemorySnapshotCoordinator::class);
    }

    /**
     * Binds the response-header registry: the per-type declarative
     * cache + deprecation/sunset config projected off the discovered
     * {@see \haddowg\JsonApiLaravel\Discovery\ResourceDescriptor}s (a discovery-time
     * projection, like the Authorizer config), layered over each server's own
     * `jsonapi.servers.<name>.defaults` and then the global `jsonapi.defaults.*`, plus the
     * operations and actions each type deprecates on their own. The {@see \haddowg\JsonApiLaravel\Http\ResponseHeadersMiddleware}
     * queries it per request.
     */
    private function registerResponseHeaders(): void
    {
        $this->app->singleton(ResponseHeadersRegistry::class, static function (Container $app): ResponseHeadersRegistry {
            /** @var Discovery $discovery */
            $discovery = $app->make(Discovery::class);

            // Keyed by server, then type, like the authorization config.
            $byServer = [];
            foreach ($discovery->resources() as $descriptor) {
                if ($descriptor->headers !== []) {
                    foreach ($descriptor->servers as $server) {
                        $byServer[$server][$descriptor->type] = $descriptor->headers;
                    }
                }
            }

            foreach ([...$discovery->resources(), ...$discovery->serializers()] as $descriptor) {
                if ($descriptor->deprecatedOperations !== []) {
                    foreach ($descriptor->servers as $server) {
                        $byServer[$server][$descriptor->type]['deprecated_operations'] = $descriptor->deprecatedOperations;
                    }
                }
            }

            foreach ($discovery->actions() as $action) {
                if ($action->deprecated) {
                    foreach ($action->methods as $method) {
                        $byServer[$action->server][$action->type]['deprecated_operations'][] = 'action.' . $action->path . '.' . \strtolower($method);
                    }
                }
            }

            $global = ResponseHeaderDefaultsConfig::fromBlock(config('jsonapi.defaults'), 'jsonapi.defaults');
            $servers = config('jsonapi.servers', []);

            return new ResponseHeadersRegistry(
                [],
                $global['cache'],
                $global['deprecation'],
                $byServer,
                ResponseHeaderDefaultsConfig::forServers(\is_array($servers) ? $servers : []),
            );
        });
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__ . '/../config/jsonapi.php' => $this->app->configPath('jsonapi.php'),
        ], 'jsonapi-config');

        $this->assertOutputTimezones();
        $this->assertLinkObjects();
        $this->assertRedocVersion();
        $this->assertYamlAvailable();

        $this->registerRouteMacro();
        JsonApiRoute::registerMacro();
        $this->registerEventSubscribers();

        /** @var JsonApiManager $manager */
        $manager = $this->app->make(JsonApiManager::class);
        // Skip auto-registration (and the discovery scan behind it) when the app is
        // serving from a compiled route cache — Laravel's own `loadRoutesFrom()` guards
        // registration the same way. Without this, every `route:cache`d request would
        // re-run discovery and re-add every route into the runtime collection
        // (registration is route:cache-safe). Discovery stays lazy, so the
        // dispatch + exception-render paths still resolve it on first use.
        $routesAreCached = $this->app instanceof CachesRoutes && $this->app->routesAreCached();
        if ($manager->shouldRegisterRoutes() && !$routesAreCached) {
            /** @var RouteRegistrar $registrar */
            $registrar = $this->app->make(RouteRegistrar::class);
            /** @var Router $router */
            $router = $this->app->make('router');
            $registrar->registerConfiguredServers($router);
            $this->registerOpenApiRoutes($router);
        }

        $this->registerExceptionRenderable();
        $this->registerConsole();
    }

    /**
     * Fails the boot on a `link_objects`, `reject_read_only_attributes` or `openapi.examples`
     * that is not a boolean or null, and on a bad value in the global or any server's
     * response-header `defaults`.
     */
    private function assertLinkObjects(): void
    {
        $servers = config('jsonapi.servers', []);

        LinkObjectsConfig::assertValid(config('jsonapi.link_objects'), \is_array($servers) ? $servers : []);
        ReadOnlyAttributesConfig::assertValid(config('jsonapi.reject_read_only_attributes'), \is_array($servers) ? $servers : []);
        ExamplesConfig::assertValid(config('jsonapi.openapi.examples'), \is_array($servers) ? $servers : []);
        ResponseHeaderDefaultsConfig::assertValid(config('jsonapi.defaults'), \is_array($servers) ? $servers : []);
    }

    /**
     * Fails the boot on a `jsonapi.openapi.ui.redoc_version` that is not an exact 2.x or
     * 3.x release, rather than on the first request for the viewer.
     */
    private function assertRedocVersion(): void
    {
        OpenApiUiConfig::redocVersion(config('jsonapi.openapi.ui.redoc_version'));
    }

    /**
     * Fails the boot when `jsonapi.openapi.yaml.enabled` is true but symfony/yaml is not
     * installed, rather than on the first request for the YAML document.
     */
    private function assertYamlAvailable(): void
    {
        OpenApiConfigResolver::yamlEnabled(config('jsonapi.openapi.yaml.enabled'), \class_exists(Yaml::class));
    }

    /**
     * Fails the boot on an `output_timezone` PHP does not recognise, rather than on the
     * first JSON:API request that builds the server.
     */
    private function assertOutputTimezones(): void
    {
        $servers = config('jsonapi.servers', []);

        OutputTimezoneConfig::assertValid(config('jsonapi.output_timezone'), \is_array($servers) ? $servers : []);
    }

    /**
     * Binds the PSR-7 bridge: nyholm's factory (implements every PSR-17 factory
     * interface) drives both the Laravel→PSR-7 request conversion and the PSR-7
     * factories core's response rendering needs; the Symfony bridge converts requests
     * in and responses out.
     */
    private function registerPsrBridge(): void
    {
        $this->app->singleton(Psr17Factory::class);

        $this->app->singleton(PsrHttpFactory::class, static function (Container $app): PsrHttpFactory {
            $psr17 = $app->make(Psr17Factory::class);

            return new PsrHttpFactory($psr17, $psr17, $psr17, $psr17);
        });

        $this->app->singleton(HttpFoundationFactory::class);
    }

    private function registerDiscovery(): void
    {
        $this->app->singleton(DiscoveryScanner::class);

        $this->app->singleton(Discovery::class, static function (Container $app): Discovery {
            /** @var JsonApiManager $manager */
            $manager = $app->make(JsonApiManager::class);

            /** @var list<string> $configPaths */
            $configPaths = config('jsonapi.discovery.paths', []);
            /** @var string|null $cachePath */
            $cachePath = config('jsonapi.discovery.cache');
            // The commands that rewrite the snapshot boot from a live scan, so the routes
            // they register and validate match the code rather than the old snapshot.
            if ($app instanceof \Illuminate\Foundation\Application && $app->runningConsoleCommand('optimize', 'jsonapi:optimize')) {
                $cachePath = null;
            }

            return new Discovery(
                $app->make(DiscoveryScanner::class),
                [...$configPaths, ...$manager->discoveryPaths()],
                $manager->registeredClasses(),
                $cachePath,
            );
        });

        // The `type → model` map behind the auto-registered reference Eloquent pair.
        // Resolved lazily off the memoized discovery descriptors (a snapshot
        // load or a live scan alike) at first registry use — never at boot — so
        // `route:cache` / `jsonapi:optimize` timing is untouched. A snapshot written by
        // `jsonapi:optimize` carries the resolved map, so no request inflects.
        $this->app->singleton(ModelMapResolver::class, static function (Container $app): ModelMapResolver {
            /** @var Discovery $discovery */
            $discovery = $app->make(Discovery::class);
            /** @var string|null $namespace */
            $namespace = config('jsonapi.eloquent.model_namespace', 'App\\Models');

            return new ModelMapResolver($discovery->resources(), $namespace, $discovery->modelMap($namespace));
        });
    }

    /**
     * Binds the federation services: the remote types each server registers
     * (`jsonapi.federation.remote_types`), the header holder the
     * {@see CaptureFederationContext} middleware fills, and the {@see RemoteDataProvider}
     * with the transport to the owners, which the provider registry adds once a server
     * registers a remote type.
     */
    private function registerFederation(): void
    {
        $this->app->singleton(RemoteTypeRegistry::class, static function (Container $app): RemoteTypeRegistry {
            /** @var array<string, list<string>|string> $paths */
            $paths = config('jsonapi.federation.remote_types', []);
            /** @var array<string, mixed> $servers */
            $servers = config('jsonapi.servers', []);

            return new RemoteTypeRegistry(
                $paths,
                \array_map(\strval(...), \array_keys($servers)),
                static fn(): ?\Illuminate\Http\Request => $app->bound('request') ? $app->make('request') : null,
            );
        });

        $this->app->singleton(FederationContextHolder::class);

        $this->app->singleton(RemoteDataProvider::class, static function (Container $app): RemoteDataProvider {
            /** @var array<string, mixed> $federation */
            $federation = config('jsonapi.federation', []);
            /** @var array<string, mixed> $servers */
            $servers = config('jsonapi.servers', []);
            $types = $app->make(RemoteTypeRegistry::class);
            $owners = FederationConfig::owners($federation);
            $transport = \is_string($federation['transport'] ?? null) ? $federation['transport'] : null;
            if ($transport === null) {
                FederationConfig::assertOwnersConfigured($types, $owners);
            }

            return new RemoteDataProvider(
                $types,
                static fn(): RemoteTransportInterface => FederationConfig::transport($app, $transport, $owners),
                $app->make(FederationContextHolder::class),
                static fn(): ServerRegistry => $app->make(ServerRegistry::class),
                \array_map(\strval(...), \array_keys($servers)),
                $app->bound(LoggerInterface::class) ? $app->make(LoggerInterface::class) : null,
                \is_numeric($federation['max_url_length'] ?? null) ? (int) $federation['max_url_length'] : RemoteDataProvider::DEFAULT_MAX_URL_LENGTH,
                \is_numeric($federation['max_partitions'] ?? null) ? (int) $federation['max_partitions'] : RemoteDataProvider::DEFAULT_MAX_PARTITIONS,
                FederationConfig::baseUris($owners),
                static fn(): ?\haddowg\JsonApi\Operation\Target => $app->bound('request') ? $app->make(TargetResolver::class)->resolveFromRequest($app->make('request')) : null,
            );
        });
    }

    /**
     * Binds the data-provider and data-persister registries, each assembled from the
     * explicit {@see JsonApiManager} registrations plus the discovered SPI classes,
     * sorted by descending priority (highest first, ties keeping registration order).
     *
     * When the resolved `type → model` map is non-empty, the reference
     * Eloquent provider/persister pair over that map joins each registry at
     * {@see ELOQUENT_AUTO_PRIORITY} (`-256`) — below every hand registration, claiming
     * only the mapped types, so the zero-config Eloquent flow works while any explicit
     * wiring shadows it and an unmapped type keeps failing exactly as before.
     */
    private function registerRegistries(): void
    {
        $this->app->singleton(DataProviderRegistry::class, function (Container $app): DataProviderRegistry {
            /** @var JsonApiManager $manager */
            $manager = $app->make(JsonApiManager::class);
            /** @var Discovery $discovery */
            $discovery = $app->make(Discovery::class);

            $registrations = $manager->providerRegistrations();
            foreach ($discovery->providers() as $class) {
                $registrations[] = ['provider' => $class, 'priority' => 0];
            }

            $modelByType = $app->make(ModelMapResolver::class)->map();
            if ($modelByType !== []) {
                /** @var iterable<\haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentFilterArmInterface<\Illuminate\Database\Eloquent\Model>> $filterArms */
                $filterArms = $app->tagged(self::ELOQUENT_FILTER_ARM_TAG);
                /** @var iterable<\haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentSortArmInterface<\Illuminate\Database\Eloquent\Model>> $sortArms */
                $sortArms = $app->tagged(self::ELOQUENT_SORT_ARM_TAG);

                $registrations[] = [
                    'provider' => new EloquentDataProvider(
                        $modelByType,
                        filterArms: $filterArms,
                        sortArms: $sortArms,
                        idEncoders: $app->make(IdEncoderResolver::class),
                    ),
                    'priority' => self::ELOQUENT_AUTO_PRIORITY,
                ];
            }

            // Ahead of every application provider: it claims only the request's server's remote
            // types, which a local provider may serve on another server.
            if (config('jsonapi.federation.remote_types', []) !== []) {
                $registrations[] = ['provider' => $app->make(RemoteDataProvider::class), 'priority' => self::REMOTE_PROVIDER_PRIORITY];
            }

            \usort($registrations, static fn(array $a, array $b): int => $b['priority'] <=> $a['priority']);

            $providers = [];
            foreach ($registrations as $registration) {
                $candidate = $registration['provider'];
                $provider = $candidate instanceof DataProviderInterface ? $candidate : $app->make($candidate);
                if (!$provider instanceof DataProviderInterface) {
                    throw new \LogicException(\sprintf(
                        'A registered JSON:API data provider must implement %s; got %s.',
                        DataProviderInterface::class,
                        \is_string($candidate) ? $candidate : \get_debug_type($candidate),
                    ));
                }
                $providers[] = $provider;
            }

            return new DataProviderRegistry($providers);
        });

        $this->app->singleton(DataPersisterRegistry::class, function (Container $app): DataPersisterRegistry {
            /** @var JsonApiManager $manager */
            $manager = $app->make(JsonApiManager::class);
            /** @var Discovery $discovery */
            $discovery = $app->make(Discovery::class);

            $registrations = $manager->persisterRegistrations();
            foreach ($discovery->persisters() as $class) {
                $registrations[] = ['persister' => $class, 'priority' => 0];
            }

            // The write half of the auto-registered reference pair, over the SAME
            // memoized map the read provider claims.
            $modelByType = $app->make(ModelMapResolver::class)->map();
            if ($modelByType !== []) {
                $registrations[] = [
                    'persister' => new EloquentDataPersister($modelByType, idEncoders: $app->make(IdEncoderResolver::class)),
                    'priority' => self::ELOQUENT_AUTO_PRIORITY,
                ];
            }

            \usort($registrations, static fn(array $a, array $b): int => $b['priority'] <=> $a['priority']);

            $persisters = [];
            foreach ($registrations as $registration) {
                $candidate = $registration['persister'];
                $persister = $candidate instanceof DataPersisterInterface ? $candidate : $app->make($candidate);
                if (!$persister instanceof DataPersisterInterface) {
                    throw new \LogicException(\sprintf(
                        'A registered JSON:API data persister must implement %s; got %s.',
                        DataPersisterInterface::class,
                        \is_string($candidate) ? $candidate : \get_debug_type($candidate),
                    ));
                }
                $persisters[] = $persister;
            }

            return new DataPersisterRegistry($persisters);
        });
    }

    /**
     * Binds the always-on validation bridge: the pointer builder, the
     * {@see ConstraintTranslator} (its class-keyed extension point assembled from the
     * explicit {@see JsonApiManager} registrations, the discovered translators, and the
     * tagged container bindings), and the {@see ResourceValidator} / {@see FilterValueValidator}
     * that give a resource's constraint metadata teeth as `422`/`400` respectively.
     */
    private function registerValidation(): void
    {
        $this->app->singleton(JsonPointerBuilder::class);

        $this->app->singleton(ConstraintTranslator::class, function (Container $app): ConstraintTranslator {
            return new ConstraintTranslator($this->constraintTranslators($app));
        });

        // The core opis value-validator gives a Shape constraint teeth. Registered only
        // when opis/json-schema is installed — without it a Shape still documents its
        // OpenAPI shape but is not value-validated (the same optional posture the
        // testing kit's schema assertions have). Independent of any structural-linter
        // toggle: a declared Shape exists solely to be enforced.
        $opisInstalled = \class_exists(\Opis\JsonSchema\Validator::class);
        if ($opisInstalled) {
            $this->app->singleton(SchemaValueValidator::class);
        }

        $this->app->singleton(ResourceValidator::class, function (Container $app) use ($opisInstalled): ResourceValidator {
            return new ResourceValidator(
                $app->make(\Illuminate\Contracts\Validation\Factory::class),
                $app->make(ConstraintTranslator::class),
                $app->make(JsonPointerBuilder::class),
                $opisInstalled ? $app->make(SchemaValueValidator::class) : null,
                static fn(): DataProviderRegistry => $app->make(DataProviderRegistry::class),
            );
        });
        $this->app->singleton(FilterValueValidator::class);
    }

    /**
     * The registered constraint translators, in resolution order: the explicit
     * {@see JsonApiManager} registrations, then the discovered translator classes, then
     * the tagged container bindings — each resolved to an instance and instanceof-guarded.
     *
     * @return list<ConstraintTranslatorInterface>
     */
    private function constraintTranslators(Container $app): array
    {
        /** @var JsonApiManager $manager */
        $manager = $app->make(JsonApiManager::class);
        /** @var Discovery $discovery */
        $discovery = $app->make(Discovery::class);

        /** @var list<ConstraintTranslatorInterface|class-string<ConstraintTranslatorInterface>> $candidates */
        $candidates = $manager->constraintTranslatorRegistrations();
        foreach ($discovery->translators() as $class) {
            $candidates[] = $class;
        }
        /** @var iterable<ConstraintTranslatorInterface> $tagged */
        $tagged = $app->tagged(self::CONSTRAINT_TRANSLATOR_TAG);
        foreach ($tagged as $translator) {
            $candidates[] = $translator;
        }

        $translators = [];
        foreach ($candidates as $candidate) {
            $translator = $candidate instanceof ConstraintTranslatorInterface ? $candidate : $app->make($candidate);
            if (!$translator instanceof ConstraintTranslatorInterface) {
                throw new \LogicException(\sprintf(
                    'A registered JSON:API constraint translator must implement %s; got %s.',
                    ConstraintTranslatorInterface::class,
                    \is_string($candidate) ? $candidate : \get_debug_type($candidate),
                ));
            }
            $translators[] = $translator;
        }

        return $translators;
    }

    /**
     * Binds the policy-first {@see Authorizer}: the per-server, per-type
     * authorization overrides (dedicated `policy:` class + ability renames/disables) are
     * projected off the discovered {@see \haddowg\JsonApiLaravel\Discovery\ResourceDescriptor}s
     * once, at first resolution (after discovery + application service providers have
     * run), and paired with the application's {@see Gate}. Types with no override still
     * flow through the Gate path (honouring any `Gate::policy()`/`Gate::define()` the
     * application registered), inert when neither exists.
     */
    private function registerAuthorization(): void
    {
        $this->app->singleton(Authorizer::class, static function (Container $app): Authorizer {
            /** @var Discovery $discovery */
            $discovery = $app->make(Discovery::class);

            // Keyed by server, then type: two servers may expose one type through different
            // resource classes, and each must enforce only its own resource's declaration.
            $servers = [];
            foreach ($discovery->resources() as $descriptor) {
                // The resource class is carried as the class-level subject token so a
                // declared policy can enforce viewAny/create even for a read-only type that
                // mints no list instance (see Authorizer::authorizeViaPolicy).
                $authorization = new ResourceAuthorization(
                    $descriptor->policy,
                    $descriptor->abilities,
                    $descriptor->class,
                );
                foreach ($descriptor->servers as $server) {
                    $servers[$server][$descriptor->type] = $authorization;
                }
            }

            /** @var \Illuminate\Contracts\Auth\Access\Gate $gate */
            $gate = $app->make(\Illuminate\Contracts\Auth\Access\Gate::class);

            return new Authorizer($gate, [], $servers);
        });
    }

    /**
     * Binds the relationship-read machinery: the thin
     * {@see TypeMetadataResolver} (relation metadata off the Server), the provider-agnostic
     * {@see RelationCriteriaFactory}, the {@see RelatedIncludeBatcher} (the `?include`
     * eager-load orchestrator) and {@see RelationCountBatcher} (the `?withCount` count
     * orchestrator), and the request-scoped {@see RequestScopedRelationshipCount} count-seam
     * holder threaded into every Server and swapped per read by the handler.
     */
    private function registerRelationships(): void
    {
        $this->app->singleton(TypeMetadataResolver::class);
        $this->app->singleton(RelationCriteriaFactory::class);
        // Caches each type's declared document meta per server, type and operation.
        $this->app->singleton(DocumentMetaResolver::class);
        $this->app->singleton(RequestMetaResolver::class);

        // The count/pagination/linkage seam holders are stable singletons (injected into the
        // memoized Server once); the handler clears all three at the start of every dispatch
        // and swaps each read's per-request backing in, so a long-lived worker (Octane/queue)
        // never inherits a prior request's backing. A scoped() rebind would be ineffective:
        // the memoized Server and the singleton handler capture the instances at construction.
        $this->app->singleton(RequestScopedRelationshipCount::class);
        $this->app->singleton(RequestScopedRelationshipPagination::class);
        $this->app->singleton(ViewableRows::class);
        $this->app->singleton(GuardedTypes::class);
        $this->app->singleton(IdentifiedMorphTargets::class);
        $this->app->singleton(IdentifiedMorphMembers::class);
        $this->app->singleton(ForeignKeyReads::class);
        $this->app->singleton(ScopedToOneTargets::class);
        $this->app->singleton(RequestScopedRelationshipLinkage::class);

        $this->app->singleton(RelatedIncludeBatcher::class, static function (Container $app): RelatedIncludeBatcher {
            return new RelatedIncludeBatcher(
                $app->make(DataProviderRegistry::class),
                $app->make(TypeMetadataResolver::class),
                $app->make(ScopedPolymorphicMembers::class),
                $app->make(IdentifiedMorphTargets::class),
                $app->make(IdentifiedMorphMembers::class),
                toOne: $app->make(ScopedToOneTargets::class),
                windows: $app->make(RelationshipWindowBatcher::class),
                foreignKeys: $app->make(ForeignKeyReads::class),
                rows: $app->make(ViewableRows::class),
                guarded: $app->make(GuardedTypes::class),
                serverNames: $app->make(ServerNames::class),
            );
        });

        $this->app->singleton(RelationCountBatcher::class, static function (Container $app): RelationCountBatcher {
            return new RelationCountBatcher(
                $app->make(DataProviderRegistry::class),
                $app->make(TypeMetadataResolver::class),
                $app->make(RelationCriteriaFactory::class),
                $app->make(ScopedPolymorphicMembers::class),
                $app->make(IdentifiedMorphMembers::class),
                $app->make(ForeignKeyReads::class),
            );
        });

        // The Relationship Queries profile orchestrator: it windows each rendered to-many
        // relation to page 1 of its relatedQuery-ordered/filtered set through the provider's
        // batched fetch (the Eloquent groupLimit/ROW_NUMBER push-down) and supplies the linkage +
        // pagination out-of-band via the two holders above.
        $this->app->singleton(RelationshipWindowBatcher::class, static function (Container $app): RelationshipWindowBatcher {
            return new RelationshipWindowBatcher(
                $app->make(DataProviderRegistry::class),
                $app->make(TypeMetadataResolver::class),
                $app->make(RelationCriteriaFactory::class),
                $app->make(FilterValueValidator::class),
                $app->make(ScopedToOneTargets::class),
                $app->make(ScopedPolymorphicMembers::class),
                $app->make(ForeignKeyReads::class),
            );
        });
    }

    /**
     * Binds the {@see ServerRegistry}: one {@see ServerFactory} per configured server,
     * each holding that server's resource class-strings and building its immutable core
     * {@see \haddowg\JsonApi\Server\Server} lazily on first dispatch. Also binds the
     * {@see IdEncoderResolver} the reference Eloquent provider/persister decode wire
     * ids through — resolving a type's resource from the SAME memoized
     * discovery descriptors, constructed via the container on first use.
     */
    private function registerServers(): void
    {
        // The atomic endpoint's path, which an Atomic Operations result's describedby names.
        $this->app->when(JsonApiController::class)
            ->needs('$atomicPath')
            ->giveConfig('jsonapi.atomic_operations.path', '/operations');

        $this->app->singleton(IdEncoderResolver::class, static function (Container $app): IdEncoderResolver {
            return new IdEncoderResolver(
                $app->make(Discovery::class),
                static function (string $class) use ($app): object {
                    $instance = $app->make($class);
                    \assert(\is_object($instance));

                    return $instance;
                },
            );
        });

        $this->app->singleton(ServerNames::class);
        $this->app->singleton(ServerRegistry::class, function (Container $app): ServerRegistry {
            /** @var Discovery $discovery */
            $discovery = $app->make(Discovery::class);
            $psr17 = $app->make(Psr17Factory::class);
            $handler = $app->make(CrudOperationHandler::class);

            // One resolver per server, so a resource the container shares (a singleton) is
            // never one instance across two servers' registries.
            $instances = new PerServerInstances($app);

            /** @var string $baseUri */
            $baseUri = config('jsonapi.base_uri', '');
            /** @var string $version */
            $version = config('jsonapi.version', '1.1');
            /** @var int $maxPerPage */
            $maxPerPage = config('jsonapi.pagination.max_per_page', 100);
            $maxPartitions = config('jsonapi.pagination.max_partitions', \haddowg\JsonApi\Server\Server::DEFAULT_MAX_PAGE_PARTITIONS);
            // Core refuses a cap below one when it builds the server.
            $maxPartitions = \is_numeric($maxPartitions) ? (int) $maxPartitions : \haddowg\JsonApi\Server\Server::DEFAULT_MAX_PAGE_PARTITIONS;
            /** @var int $maxIncludeDepth */
            $maxIncludeDepth = config('jsonapi.max_include_depth', 0);
            /** @var bool $strict */
            $strict = config('jsonapi.strict_query_parameters', true);

            // The server-registered profiles (`jsonapi.profiles`, class-strings), in
            // registration order — the full recognized set (default the four
            // built-ins in canonical order via ServerFactory::DEFAULT_PROFILES when the
            // key is absent from a not-yet-republished config). Instantiated once, shared
            // by every server (profiles are stateless VOs).
            /** @var list<class-string<\haddowg\JsonApi\Schema\Profile\ProfileInterface>> $profileClasses */
            $profileClasses = config('jsonapi.profiles', ServerFactory::DEFAULT_PROFILES);
            $profiles = [];
            foreach ($profileClasses as $profileClass) {
                $profile = $app->make($profileClass);
                \assert($profile instanceof \haddowg\JsonApi\Schema\Profile\ProfileInterface);
                $profiles[] = $profile;
            }

            /** @var array<string, array<string, mixed>> $serversConfig */
            $serversConfig = config('jsonapi.servers', []);
            $outputTimezone = config('jsonapi.output_timezone');

            // The stable seam holders are shared across every server and the handler.
            $relationshipCount = $app->make(RequestScopedRelationshipCount::class);
            $relationshipPagination = $app->make(RequestScopedRelationshipPagination::class);
            $relationshipLinkage = $app->make(RequestScopedRelationshipLinkage::class);

            // The storage-aware load-state predicate is optional: the Eloquent reference
            // binds one (so a lazy relation renders links-only), the in-memory witness leaves
            // it unbound (every relation treated as loaded — the standalone default).
            $loadState = $app->bound(RelationshipLoadStateInterface::class)
                ? $app->make(RelationshipLoadStateInterface::class)
                : null;
            \assert($loadState === null || $loadState instanceof RelationshipLoadStateInterface);

            // The remote types each server registers, read only when a server has some.
            $remoteTypes = config('jsonapi.federation.remote_types', []) !== [] ? $app->make(RemoteTypeRegistry::class) : null;

            $factories = [];
            foreach (\array_keys($serversConfig) as $server) {
                $server = (string) $server;
                $resourceClasses = [];
                // The per-resource serializer/hydrator overrides, keyed by
                // resource class — threaded into core's register() by the factory so the
                // overridden concern wins while the other stays field-driven.
                $serializerOverrides = [];
                $hydratorOverrides = [];
                $relatedOnlyTypes = [];
                foreach ($discovery->resourcesFor($server) as $descriptor) {
                    $resourceClasses[] = $descriptor->class;
                    if ($descriptor->relatedOnly) {
                        $relatedOnlyTypes[] = $descriptor->type;
                    }
                    if ($descriptor->serializer !== null) {
                        $serializerOverrides[$descriptor->class] = $descriptor->serializer;
                    }
                    if ($descriptor->hydrator !== null) {
                        $hydratorOverrides[$descriptor->class] = $descriptor->hydrator;
                    }
                }

                // The standalone serializers + hydrators this server exposes, keyed by
                // JSON:API type — a resource-less type
                // served through core's registerSerializerHydrator() pair (the factory
                // registers a type's two halves together, since core rejects a second
                // registration for the same type).
                $standaloneSerializers = [];
                foreach ($discovery->serializersFor($server) as $descriptor) {
                    $standaloneSerializers[$descriptor->type] = $descriptor->class;
                }
                $standaloneHydrators = [];
                foreach ($discovery->hydratorsFor($server) as $descriptor) {
                    $standaloneHydrators[$descriptor->type] = $descriptor->class;
                }

                // A server's own `base_uri` wins; without one it inherits the global value.
                $serverBaseUri = $serversConfig[$server]['base_uri'] ?? null;

                $factories[$server] = new ServerFactory(
                    $psr17,
                    $psr17,
                    $handler,
                    $instances->resolverFor($server),
                    $resourceClasses,
                    \is_string($serverBaseUri) ? $serverBaseUri : $baseUri,
                    $version,
                    $maxPerPage,
                    $maxIncludeDepth,
                    $strict,
                    $relationshipCount,
                    $loadState === null ? null : new ProviderReadLoadState(
                        $loadState,
                        static fn(): DataProviderRegistry => $app->make(DataProviderRegistry::class),
                        static fn(): \haddowg\JsonApi\Server\Server => $app->make(ServerRegistry::class)->get($server),
                    ),
                    $relationshipPagination,
                    $relationshipLinkage,
                    $this->actionLinkContributor($app, $server),
                    $app->make(\Illuminate\Contracts\Events\Dispatcher::class),
                    $server,
                    $standaloneSerializers,
                    $standaloneHydrators,
                    $serializerOverrides,
                    $hydratorOverrides,
                    $profiles,
                    // Localize/override the error catalogue through the Laravel translator
                    //: title/detail per stable error code from the jsonapi-errors
                    // translation group. The translator is always available in Laravel, so the
                    // resolver is always wired; with no jsonapi-errors lines it resolves null and
                    // core renders its inline English copy, byte-identical to today.
                    new \haddowg\JsonApiLaravel\Server\TranslatorErrorMessageResolver(
                        $app->make(\Illuminate\Contracts\Translation\Translator::class),
                    ),
                    OutputTimezoneConfig::forServer($outputTimezone, $serversConfig, $server),
                    LinkObjectsConfig::forServer(config('jsonapi.link_objects'), $serversConfig, $server),
                    // The server is resolved lazily: it is built with this authorizer.
                    new RelationAuthorizer(
                        $app->make(Authorizer::class),
                        static fn(): \haddowg\JsonApi\Server\Server => $app->make(ServerRegistry::class)->get($server),
                        $app->make(ViewableRows::class),
                        $server,
                    ),
                    $app->make(ServerNames::class),
                    ReadOnlyAttributesConfig::forServer(config('jsonapi.reject_read_only_attributes'), $serversConfig, $server),
                    // Scopes are enforced only when the app says which ones a request grants.
                    $app->bound(GrantedScopesProviderInterface::class)
                        ? static fn(): ScopeEnforcer => self::scopeEnforcer($app, $server)
                        : null,
                    $relatedOnlyTypes,
                    $maxPartitions,
                    \array_values($remoteTypes?->descriptors($server) ?? []),
                    $remoteTypes === null ? null : new RemoteTargetLoader(
                        static fn(): DataProviderRegistry => $app->make(DataProviderRegistry::class),
                        static fn(): \haddowg\JsonApi\Server\Server => $app->make(ServerRegistry::class)->get($server),
                        static fn(): ViewableRows => $app->make(ViewableRows::class),
                    ),
                );
            }

            // Points each request's links at the operations of its server's OpenAPI document.
            return new ServerRegistry(
                $factories,
                static fn(): DescribedByResolverProvider => $app->make(DescribedByResolverProvider::class),
            );
        });
    }

    /**
     * Binds the OAuth scope services. Each one the app supplies is optional and bound in its
     * own container: a {@see GrantedScopesProviderInterface} turns enforcement on, an
     * {@see OperationScopeResolverInterface} says which scopes an operation needs (none
     * without one, unless an attribute declares them), a {@see ScopeMatcherInterface}
     * replaces the exact match, and a {@see ScopeCatalogInterface} describes the scopes for
     * the OpenAPI document. Nothing is read from config but names, so `config:cache` holds.
     */
    private function registerScopes(): void
    {
        $app = $this->app;

        $this->app->singleton(ScopeTables::class, function (Container $app): ScopeTables {
            $resolver = $app->bound(OperationScopeResolverInterface::class) ? $app->make(OperationScopeResolverInterface::class) : null;
            \assert($resolver === null || $resolver instanceof OperationScopeResolverInterface);
            $catalog = $app->bound(ScopeCatalogInterface::class) ? $app->make(ScopeCatalogInterface::class) : null;
            \assert($catalog === null || $catalog instanceof ScopeCatalogInterface);
            $scheme = config('jsonapi.openapi.security.scope_scheme');
            $store = config('jsonapi.scopes.cache_store');

            $cache = null;
            if ($app->bound('cache')) {
                $manager = $app->make('cache');
                \assert($manager instanceof \Illuminate\Contracts\Cache\Factory);
                $cache = $manager->store(\is_string($store) && $store !== '' ? $store : null);
            }

            return new ScopeTables(
                $app->make(Discovery::class),
                static fn(string $server): ServerMetadataInterface => $app->make(MetadataSource::class)->forServer($server),
                $this->serverNames(),
                $resolver,
                $catalog,
                \is_string($scheme) && $scheme !== '' ? $scheme : ScopeTables::DEFAULT_SCHEME,
                $cache,
            );
        });

        $this->app->singleton(ScopeChecker::class, static fn(Container $app): ScopeChecker => new ScopeChecker(self::scopeMatcher($app)));

        // The operation catalogue: every operation a server exposes, with the Gate ability
        // guarding it and the scopes it needs, so a client can be shown what its user may call.
        $models = static function () use ($app): array {
            return $app->bound(ModelMapResolver::class) ? $app->make(ModelMapResolver::class)->map() : [];
        };
        $this->app->singleton(OperationSecuritySourceInterface::class, static fn(Container $app): OperationSecuritySource => new OperationSecuritySource(
            $app->make(Authorizer::class),
            $app->make(ActionRegistry::class),
            $app->make(\Illuminate\Contracts\Auth\Access\Gate::class),
            $models,
        ));
        $this->app->singleton(SecurityEvaluatorInterface::class, static fn(Container $app): GateSecurityEvaluator => new GateSecurityEvaluator(
            $app->make(Authorizer::class),
            $app->make(\Illuminate\Contracts\Auth\Access\Gate::class),
            $models,
        ));
        $this->app->singleton(OperationCatalog::class, static fn(Container $app): OperationCatalog => new OperationCatalog(
            static fn(string $server): ServerMetadataInterface => $app->make(MetadataSource::class)->forServer($server),
            $app->make(OperationSecuritySourceInterface::class),
        ));
    }

    /**
     * The app's {@see ScopeMatcherInterface}, or the exact match.
     */
    private static function scopeMatcher(Container $app): ScopeMatcherInterface
    {
        if (!$app->bound(ScopeMatcherInterface::class)) {
            return new ExactScopeMatcher();
        }

        $matcher = $app->make(ScopeMatcherInterface::class);
        \assert($matcher instanceof ScopeMatcherInterface);

        return $matcher;
    }

    /**
     * The scope enforcer one server runs, checking the table the scope tables hold for it.
     */
    private static function scopeEnforcer(Container $app, string $server): ScopeEnforcer
    {
        $granted = $app->make(GrantedScopesProviderInterface::class);
        \assert($granted instanceof GrantedScopesProviderInterface);
        $tables = $app->make(ScopeTables::class);
        \assert($tables instanceof ScopeTables);
        $logger = $app->bound(LoggerInterface::class) ? $app->make(LoggerInterface::class) : null;

        return new ScopeEnforcer(
            $granted,
            $tables->builderFor($server),
            $tables->tableFor($server),
            self::scopeMatcher($app),
            $logger instanceof LoggerInterface ? $logger : new \Psr\Log\NullLogger(),
        );
    }

    /**
     * Builds the per-server {@see ActionLinkContributor} threaded into a server's
     * {@see \haddowg\JsonApi\Server\Server} — the out-of-band merge of each linked custom
     * action's URL onto its mount type's resources. Returns `null` when the server declares no
     * resource-scope action, so a server with none pays nothing (its resource links are exactly the
     * author's + the convention self link). The serializer is resolved lazily (via the
     * memoized {@see ServerRegistry}) so building the Server — which is threaded this
     * contributor — does not recurse.
     */
    private function actionLinkContributor(Container $app, string $server): ?ResourceLinkContributorInterface
    {
        /** @var ActionRegistry $registry */
        $registry = $app->make(ActionRegistry::class);

        // Every resource-scope action may link: through asLink, or through an ActionLink
        // its type's resource declares, which only the live resource knows.
        $byType = [];
        foreach ($registry->forServer($server) as $descriptor) {
            if ($descriptor->scope === \haddowg\JsonApiLaravel\Action\ActionScope::Resource) {
                $byType[$descriptor->type][] = $descriptor;
            }
        }

        if ($byType === []) {
            return null;
        }

        $resolver = static fn(string $type): \haddowg\JsonApi\Serializer\SerializerInterface => $app->make(ServerRegistry::class)->get($server)->serializerFor($type);

        $handlerResolver = static function (string $class) use ($app): ActionHandlerInterface {
            $handler = $app->make($class);
            \assert($handler instanceof ActionHandlerInterface);

            return $handler;
        };

        $actionLinksResolver = static function (string $type) use ($app, $server): array {
            $jsonApiServer = $app->make(ServerRegistry::class)->get($server);

            return $jsonApiServer->hasResourceFor($type) ? $jsonApiServer->resourceFor($type)->allActionLinks() : [];
        };

        return new ActionLinkContributor(
            $byType,
            $resolver,
            $app->make(Authorizer::class),
            $handlerResolver,
            $actionLinksResolver,
            static fn(): \haddowg\JsonApi\Server\ServerInterface => $app->make(ServerRegistry::class)->get($server),
        );
    }

    /**
     * Binds the OpenAPI subtree: the resolved {@see OpenApiConfig},
     * the metadata resolvers + {@see MetadataSource} (core's metadata contract, read from
     * discovery), the {@see DocumentFactory} (+ tagged {@see OpenApiFactoryInterface}
     * decorators) and {@see JsonSchemaFactory}, the {@see ArtifactStore}, and the two
     * warmers the optimize pipeline runs.
     */
    private function registerOpenApi(): void
    {
        $this->app->singleton(OpenApiConfig::class, function (Container $app): OpenApiConfig {
            /** @var array<string, mixed> $openapi */
            $openapi = config('jsonapi.openapi', []);

            $servers = config('jsonapi.servers', []);

            return (new OpenApiConfigResolver())->resolve($openapi, $this->serverNames(), \is_array($servers) ? $servers : []);
        });

        $this->app->singleton(TagNameResolver::class);
        $this->app->singleton(IncludePathResolver::class);

        $this->app->singleton(MetadataSource::class, function (Container $app): MetadataSource {
            /** @var OpenApiConfig $config */
            $config = $app->make(OpenApiConfig::class);
            /** @var bool $atomicEnabled */
            $atomicEnabled = config('jsonapi.atomic_operations.enabled', false);
            /** @var string $atomicPath */
            $atomicPath = config('jsonapi.atomic_operations.path', '/operations');
            $atomicScopes = config('jsonapi.atomic_operations.scopes');
            if ($atomicScopes !== null) {
                \haddowg\JsonApiLaravel\Attribute\OperationScopes::assertList('jsonapi.atomic_operations.scopes', $atomicScopes);
            }
            /** @var list<string>|null $atomicScopes */

            $actions = $app->bound(ActionMetadataProviderInterface::class)
                ? $app->make(ActionMetadataProviderInterface::class)
                : null;
            \assert($actions === null || $actions instanceof ActionMetadataProviderInterface);

            return new MetadataSource(
                $app->make(ServerRegistry::class),
                $app->make(Discovery::class),
                $app->make(TypeMetadataResolver::class),
                $app->make(TagNameResolver::class),
                $app->make(IncludePathResolver::class),
                $this->serverNames(),
                $config->serverDocuments,
                $atomicEnabled,
                $atomicPath,
                $actions,
                new PrefixServers($app->make(Router::class)),
                $app->make(RelationCriteriaFactory::class),
                $app->make(DocumentUrlProvider::class),
                $atomicScopes,
                $app->make(ScopeTables::class),
                $app->tagged(self::ERROR_SOURCE_TAG),
                new OperationSecurityFacts(
                    $app->make(Authorizer::class),
                    $app->make(\Illuminate\Contracts\Auth\Access\Gate::class),
                    $app->make(DataProviderRegistry::class),
                    $app->make(DataPersisterRegistry::class),
                    $app->make(Router::class),
                ),
                $app->make(DataPersisterRegistry::class),
                $app->make(DataProviderRegistry::class),
            );
        });

        // The URL each server's describedby links point into: a configured
        // document_url, else the path of the route serving the document. Null when
        // describedby or generation is off, or no route serves it, so links then carry none.
        $this->app->singleton(DocumentUrlProvider::class, static function (Container $app): DocumentUrlProvider {
            /** @var OpenApiConfig $config */
            $config = $app->make(OpenApiConfig::class);
            /** @var UrlGenerator $url */
            $url = $app->make(UrlGenerator::class);

            return new DocumentUrlProvider($url, $config->enabled && $config->describedby, $config->combined, $config->documentUrl, $app->make(DocumentRouteLocator::class));
        });

        // Finds the app's own route to the OpenAPI controller when the package's named
        // document routes aren't registered.
        $this->app->singleton(DocumentRouteLocator::class, function (Container $app): DocumentRouteLocator {
            /** @var OpenApiConfig $config */
            $config = $app->make(OpenApiConfig::class);
            /** @var Router $router */
            $router = $app->make('router');
            /** @var UrlGenerator $url */
            $url = $app->make(UrlGenerator::class);
            /** @var bool $debug */
            $debug = config('app.debug', false);

            return new DocumentRouteLocator($router, $url, $app->make(ArtifactStore::class), $this->serverNames(), $config->combined, $debug);
        });

        // The served document's JSON and YAML URLs, for the viewer's download links.
        $this->app->singleton(OpenApiDocumentUrls::class, function (Container $app): OpenApiDocumentUrls {
            /** @var OpenApiConfig $config */
            $config = $app->make(OpenApiConfig::class);
            /** @var Router $router */
            $router = $app->make('router');
            /** @var UrlGenerator $url */
            $url = $app->make(UrlGenerator::class);
            /** @var bool $debug */
            $debug = config('app.debug', false);

            return new OpenApiDocumentUrls(
                $url,
                $config->combined,
                $config->yamlEnabled,
                $config->jsonPath,
                $app->make(DocumentRouteLocator::class),
                new DocumentRouteLocator($router, $url, $app->make(ArtifactStore::class), $this->serverNames(), $config->combined, $debug, OpenApiYamlController::class),
            );
        });

        $this->app->singleton(DocumentRouteWarmer::class, static function (Container $app): DocumentRouteWarmer {
            /** @var OpenApiConfig $config */
            $config = $app->make(OpenApiConfig::class);
            /** @var bool $debug */
            $debug = config('app.debug', false);

            $logger = $app->bound(LoggerInterface::class) ? $app->make(LoggerInterface::class) : null;
            \assert($logger === null || $logger instanceof LoggerInterface);

            return new DocumentRouteWarmer(
                $app->make(DocumentRouteLocator::class),
                $app->make(ArtifactStore::class),
                $config->enabled && $config->describedby && $config->documentUrl === null,
                $debug || $config->exposeInProd,
                $logger,
            );
        });

        $this->app->singleton(DescribedByResolverProvider::class, static function (Container $app): DescribedByResolverProvider {
            /** @var OpenApiConfig $config */
            $config = $app->make(OpenApiConfig::class);
            /** @var bool $debug */
            $debug = config('app.debug', false);

            return new DescribedByResolverProvider(
                $app->make(DocumentUrlProvider::class),
                $app->make(ArtifactStore::class),
                static fn(): DocumentFactory => $app->make(DocumentFactory::class),
                $config->combined,
                $debug,
            );
        });

        $this->app->singleton(ArtifactStore::class, static function (Container $app): ArtifactStore {
            /** @var string|null $path */
            $path = config('jsonapi.openapi.cache_path');
            $dir = \is_string($path) && $path !== '' ? $path : storage_path('framework/cache/jsonapi-openapi');
            /** @var OpenApiConfig $config */
            $config = $app->make(OpenApiConfig::class);

            // The serve artifact is fingerprinted with this package's version as well as
            // core's, so either upgrade without `optimize` reads as a missing artifact.
            return new ArtifactStore($dir, new ServeArtifactCodec([ArtifactStore::PACKAGE], $config->serveAllowedClasses));
        });

        $this->app->singleton(DocumentFactory::class, function (Container $app): DocumentFactory {
            /** @var OpenApiConfig $config */
            $config = $app->make(OpenApiConfig::class);
            /** @var iterable<\haddowg\JsonApiLaravel\OpenApi\OpenApiFactoryInterface> $decorators */
            $decorators = $app->tagged(self::OPENAPI_FACTORY_TAG);

            return new DocumentFactory(
                $app->make(MetadataSource::class),
                $config->enumDescriptionMode,
                $decorators,
            );
        });

        // Per-request customisation: the controllers take the tagged serve
        // decorators, which the CLI exports never see.
        $this->app->bind(OpenApiController::class, static function (Container $app): OpenApiController {
            /** @var OpenApiConfig $config */
            $config = $app->make(OpenApiConfig::class);
            /** @var iterable<\haddowg\JsonApiLaravel\OpenApi\OpenApiServeDecoratorInterface> $decorators */
            $decorators = $app->tagged(self::OPENAPI_SERVE_DECORATOR_TAG);

            return new OpenApiController(
                $app->make(DocumentFactory::class),
                $app->make(ArtifactStore::class),
                $decorators,
                $config->cacheControl,
            );
        });

        $this->app->bind(OpenApiYamlController::class, static function (Container $app): OpenApiYamlController {
            /** @var OpenApiConfig $config */
            $config = $app->make(OpenApiConfig::class);
            /** @var iterable<\haddowg\JsonApiLaravel\OpenApi\OpenApiServeDecoratorInterface> $decorators */
            $decorators = $app->tagged(self::OPENAPI_SERVE_DECORATOR_TAG);

            return new OpenApiYamlController(
                $app->make(DocumentFactory::class),
                $app->make(ArtifactStore::class),
                $decorators,
                $config->cacheControl,
                $config->yamlEnabled,
            );
        });

        $this->app->bind(JsonSchemaController::class, static function (Container $app): JsonSchemaController {
            /** @var OpenApiConfig $config */
            $config = $app->make(OpenApiConfig::class);
            /** @var iterable<\haddowg\JsonApiLaravel\OpenApi\JsonSchemaServeDecoratorInterface> $decorators */
            $decorators = $app->tagged(self::JSON_SCHEMA_SERVE_DECORATOR_TAG);

            return new JsonSchemaController(
                $app->make(JsonSchemaFactory::class),
                $app->make(ArtifactStore::class),
                $decorators,
                $config->cacheControl,
            );
        });

        $this->app->singleton(JsonSchemaFactory::class, static function (Container $app): JsonSchemaFactory {
            /** @var OpenApiConfig $config */
            $config = $app->make(OpenApiConfig::class);

            return new JsonSchemaFactory(
                $app->make(ServerRegistry::class),
                $app->make(TypeMetadataResolver::class),
                $app->make(Discovery::class),
                $app->make(MetadataSource::class),
                $config->enumDescriptionMode,
            );
        });

        $this->app->singleton(DocumentWarmer::class, function (Container $app): DocumentWarmer {
            /** @var OpenApiConfig $config */
            $config = $app->make(OpenApiConfig::class);

            $logger = $app->bound(LoggerInterface::class) ? $app->make(LoggerInterface::class) : null;
            \assert($logger === null || $logger instanceof LoggerInterface);

            return new DocumentWarmer(
                $app->make(DocumentFactory::class),
                $app->make(JsonSchemaFactory::class),
                $app->make(ArtifactStore::class),
                $this->serverNames(),
                $config->enabled,
                $config->combined,
                $config->publicPath,
                $logger,
            );
        });

        $this->app->singleton(ServableResourceWarmer::class, function (Container $app): ServableResourceWarmer {
            return new ServableResourceWarmer(
                $app->make(ServerRegistry::class),
                $app->make(Discovery::class),
                $app->make(DataProviderRegistry::class),
                $app->make(DataPersisterRegistry::class),
                $app->make(TypeMetadataResolver::class),
                $app->make(MetadataSource::class),
                $this->serverNames(),
                $app->make(ActionRegistry::class),
                $app->bound(LoggerInterface::class) ? $app->make(LoggerInterface::class) : null,
                config('jsonapi.federation.remote_types', []) !== [] ? $app->make(RemoteTypeRegistry::class) : null,
            );
        });
    }

    /**
     * Registers the OpenAPI documentation routes (gated by the expose rule) through the
     * {@see OpenApiRouteRegistrar}, route:cache-safe like the CRUD routes.
     */
    private function registerOpenApiRoutes(Router $router): void
    {
        /** @var OpenApiConfig $config */
        $config = $this->app->make(OpenApiConfig::class);
        /** @var bool $debug */
        $debug = config('app.debug', false);

        (new OpenApiRouteRegistrar($config, $this->serverNames(), $debug))->register($router);
    }

    /**
     * Registers the artisan commands (exports + the optimize/clear pair) and wires the
     * optimize pipeline so `php artisan optimize` warms the JSON:API artifacts + validates
     * servability, and `optimize:clear` clears them.
     */
    private function registerConsole(): void
    {
        $this->commands([
            OpenApiExportCommand::class,
            JsonSchemaExportCommand::class,
            OptimizeCommand::class,
            ClearCommand::class,
        ]);

        $this->optimizes(
            optimize: 'jsonapi:optimize',
            clear: 'jsonapi:clear',
            key: 'jsonapi',
        );
    }

    /**
     * The declared server names (`jsonapi.servers` keys), `default` first — the per-server
     * type source the OpenAPI metadata + warmers iterate.
     *
     * @return list<string>
     */
    private function serverNames(): array
    {
        /** @var array<string, mixed> $servers */
        $servers = config('jsonapi.servers', []);
        $names = \array_map(static fn($name): string => (string) $name, \array_keys($servers));

        $ordered = \in_array(ServerRegistry::DEFAULT_SERVER, $names, true) ? [ServerRegistry::DEFAULT_SERVER] : [];
        foreach ($names as $name) {
            if ($name !== ServerRegistry::DEFAULT_SERVER) {
                $ordered[] = $name;
            }
        }

        return $ordered;
    }

    private function registerExceptionRenderer(): void
    {
        $this->app->singleton(JsonApiExceptionRenderer::class, function (Container $app): JsonApiExceptionRenderer {
            /** @var bool $debug */
            $debug = config('app.debug', false);

            return new JsonApiExceptionRenderer(
                $app->make(ServerRegistry::class),
                $app->make(PsrHttpFactory::class),
                $app->make(HttpFoundationFactory::class),
                $debug,
                $this->exceptionMappers($app),
                $app->make(\Illuminate\Routing\Router::class),
            );
        });
    }

    /**
     * The tagged application exception mappers, resolved in registration order.
     *
     * @return iterable<ExceptionMapperInterface>
     */
    private function exceptionMappers(Container $app): iterable
    {
        /** @var iterable<ExceptionMapperInterface> $mappers */
        $mappers = $app->tagged('jsonapi.exception_mapper');

        return $mappers;
    }

    /**
     * Registers the resource lifecycle-hook subscriber as lazy
     * class-string listeners on each hook-relevant event, so an
     * {@see ResourceLifecycleHooksInterface} resource's methods run off the dispatched
     * events. Registered by class-string (not `Event::subscribe`, which would
     * construct the subscriber — and its {@see \haddowg\JsonApiLaravel\Server\ServerRegistry}/discovery
     * — at boot); the subscriber resolves from the container only when an event fires.
     * Always registered (independent of route caching), since dispatch is a runtime
     * concern. The {@see RelationshipSegmentListener} rides the same dispatcher on
     * `RouteMatched`.
     */
    private function registerEventSubscribers(): void
    {
        /** @var \Illuminate\Contracts\Events\Dispatcher $events */
        $events = $this->app->make(\Illuminate\Contracts\Events\Dispatcher::class);

        foreach (ResourceHookSubscriber::eventMap() as $event => $method) {
            $events->listen($event, [ResourceHookSubscriber::class, $method]);
        }

        $events->listen(RouteMatched::class, [RelationshipSegmentListener::class, 'handle']);
    }

    private function registerRouteMacro(): void
    {
        $app = $this->app;

        Router::macro('jsonApi', function (?string $server = null) use ($app): void {
            /** @var Router $this */
            /** @var RouteRegistrar $registrar */
            $registrar = $app->make(RouteRegistrar::class);
            $registrar->registerServer($this, $server ?? ServerRegistry::DEFAULT_SERVER);
        });
    }

    /**
     * Hooks the route-scoped {@see JsonApiExceptionRenderer} onto Laravel's exception
     * handler, so a throwable on a JSON:API route renders as a spec-compliant JSON:API
     * error document while non-JSON:API routes are left to the default handler.
     */
    private function registerExceptionRenderable(): void
    {
        $handler = $this->app->make(ExceptionHandler::class);
        if (!\method_exists($handler, 'renderable')) {
            return;
        }

        $app = $this->app;

        $handler->renderable(static function (\Throwable $throwable, Request $request) use ($app): mixed {
            /** @var JsonApiExceptionRenderer $renderer */
            $renderer = $app->make(JsonApiExceptionRenderer::class);
            if (!$renderer->handles($request, $throwable)) {
                return null;
            }

            return $renderer->render($throwable, $request);
        });
    }
}
