<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Routing;

use haddowg\JsonApi\OpenApi\Metadata\ActionDeclarations;
use haddowg\JsonApiLaravel\Action\ActionDescriptor;
use haddowg\JsonApiLaravel\Action\ActionScope;
use haddowg\JsonApiLaravel\Discovery\Discovery;
use haddowg\JsonApiLaravel\Discovery\ResourceDescriptor;
use haddowg\JsonApiLaravel\Discovery\SerializerDescriptor;
use haddowg\JsonApiLaravel\Http\JsonApiController;
use haddowg\JsonApiLaravel\Http\ResponseHeadersMiddleware;
use haddowg\JsonApiLaravel\OpenApi\Metadata\ActionMetadata;
use haddowg\JsonApiLaravel\Operation\Operation;
use haddowg\JsonApiLaravel\Operation\TargetResolver;
use haddowg\JsonApiLaravel\Server\ServerRegistry;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;

/**
 * Emits the JSON:API endpoint routes from the discovered {@see ResourceDescriptor}s +
 * {@see ActionDescriptor}s, operation-gated exactly as the Symfony bundle's route loader:
 * one literal route per operation a type declares, so an unexposed verb is unrouted
 * (Laravel 404s/405s natively) rather than reaching a handler that refuses.
 *
 *  - {@see Operation::FetchCollection} → `GET /{uriType}` — `{type}.index`
 *  - {@see Operation::Create}          → `POST /{uriType}` — `{type}.create`
 *  - {@see Operation::FetchOne}        → `GET /{uriType}/{id}` — `{type}.show`
 *  - {@see Operation::Update}          → `PATCH /{uriType}/{id}` — `{type}.update`
 *  - {@see Operation::Delete}          → `DELETE /{uriType}/{id}` — `{type}.delete`
 *
 * A singleton type ({@see \haddowg\JsonApi\Resource\SingletonResourceInterface}) is served at
 * `/{uriType}` with no `{id}`: `GET` and `PATCH` there, its relationship, related and action
 * routes under it, and nothing else ({@see addSingletonRoutes()}).
 *
 * A fetchable-by-id type additionally gets the two parametric relation GET routes (linkage
 * first so its literal `relationships` segment is never captured as a `{relationship}`), and
 * a writable type the three relationship-mutation routes.
 *
 * **Custom actions + Atomic Operations.** Per server, the opt-in Atomic Operations
 * endpoint (`POST {atomic.path}`) and the discovered custom-action routes
 * (`POST /{uriType}[/{id}]/-actions/{path}`, the author's declared methods) are emitted
 * FIRST, before the generic routes, so their literal paths win their own verbs cleanly and
 * the reserved `-actions` segment is never captured as an `{id}` (every `{id}`-carrying route
 * excludes the literal `-actions` from its id requirement, {@see idRequirement()}). A
 * configuration that would silently shadow a type's collection `POST` Create with the atomic
 * path is a build-time {@see \LogicException} ({@see guardAtomicPathCollision()}).
 *
 * **Id route pattern.** When a type's {@see \haddowg\JsonApi\Resource\Field\Id} field declares a route
 * pattern (`uuid()`/`ulid()`/`numeric()`/`pattern()`/`matchAs()`), that
 * pattern is composed INTO the `{id}` requirement — `(?!-actions(?:/|$))(?:<pattern>)` — so
 * a malformed id 404s at routing exactly as the projected OpenAPI document (which advertises
 * the same `idPattern` anchored `^(?:…)$`) declares. The pattern is read lazily from the
 * resource's own `Id` field (constructed via the container, the same lazy resolver core
 * uses), memoized per class; a type with no declared pattern keeps Laravel's single-segment
 * default. Because the composed requirement is baked into each emitted route's `where`,
 * `route:cache` serializes it and registration stays a pure function of the descriptor list.
 *
 * Route names match the bundle: `jsonapi.{type}.{action}` for the default server,
 * `jsonapi.{server}.{type}.{action}` for a named server.
 */
final class RouteRegistrar
{
    /**
     * Memoized composed `{id}` requirements, keyed by resource class-string (`''` for a
     * type with no discovered resource) — so each resource is constructed at most once to
     * read its declared Id route pattern.
     *
     * @var array<string, string>
     */
    private array $idRequirementCache = [];

    /**
     * @param array<string, array{prefix?: string, middleware?: list<string>|string, domain?: string|null, route_defaults?: array<string, string>, base_uri?: string|null, output_timezone?: string|null}> $servers the per-server route config
     * @param (\Closure(class-string): ?string)|null                                                         $idPatternResolver resolves a resource class to its {@see Id} field's declared route pattern (null when unconstrained); null disables the lookup (the single-segment default)
     * @param (\Closure(class-string): ?list<string>)|null                                                   $filterKeysResolver resolves a resource class to its filter keys (null when it cannot be read); null skips checking the filters a collection action lists
     * @param (\Closure(string): void)|null                                                                $relationOrderGuard checks a server's to-many read orders, throwing on a sort a relation doesn't accept; null skips the check
     * @param list<class-string>                                                                           $middleware         further middleware every JSON:API route runs
     */
    public function __construct(
        private readonly Discovery $discovery,
        private readonly array $servers,
        private readonly bool $atomicEnabled = false,
        private readonly string $atomicPath = '/operations',
        private readonly ?\Closure $idPatternResolver = null,
        private readonly ?\Closure $filterKeysResolver = null,
        private readonly ?\Closure $relationOrderGuard = null,
        private readonly array $middleware = [],
    ) {}

    /**
     * Registers every configured server's routes, each within its own prefix / middleware /
     * domain group — the automatic path the service provider drives.
     */
    public function registerConfiguredServers(Router $router): void
    {
        foreach ($this->servers as $server => $config) {
            $router->group($this->groupAttributes($config), function () use ($router, $server): void {
                $this->registerServer($router, $server);
            });
        }
    }

    /**
     * Registers one server's routes at the current router position (inheriting any
     * surrounding group) — the primitive the `Route::jsonApi()` macro calls for manual
     * placement.
     */
    public function registerServer(Router $router, string $server = ServerRegistry::DEFAULT_SERVER): void
    {
        $namePrefix = $server === ServerRegistry::DEFAULT_SERVER
            ? 'jsonapi.'
            : \sprintf('jsonapi.%s.', $server);

        // Refuse a configuration collision up front, then emit the atomic + action routes
        // FIRST (literal paths / declared methods) so they win over the generic routes.
        $this->guardAtomicPathCollision($server);
        if ($this->relationOrderGuard !== null) {
            ($this->relationOrderGuard)($server);
        }
        $this->addAtomicRoute($router, $server, $namePrefix);
        $this->addActionRoutes($router, $server, $namePrefix);

        foreach ($this->discovery->resourcesFor($server) as $descriptor) {
            $this->addResourceRoutes($router, $server, $namePrefix, $descriptor);
        }

        // Standalone-serializer types (no resource) are
        // emitted after the resources, matching the bundle's descriptor order (resources,
        // then standalone types) so the projected OpenAPI paths stay byte-compatible. A
        // standalone hydrator for the same type (the decoupled write half) makes the
        // allow-list's write verbs routable.
        $hydratorTypes = [];
        foreach ($this->discovery->hydratorsFor($server) as $descriptor) {
            $hydratorTypes[$descriptor->type] = true;
        }
        foreach ($this->discovery->serializersFor($server) as $descriptor) {
            $this->addSerializerRoutes($router, $server, $namePrefix, $descriptor, isset($hydratorTypes[$descriptor->type]));
        }
    }

    /**
     * Emits the operation-gated routes for a standalone type — exactly the verbs its
     * allow-list opens (a serialize-only type with an empty allow-list gets none). The
     * write verbs require the type's decoupled write half: a `Create`/`Update` in the
     * allow-list without a standalone `#[AsJsonApiHydrator]` for the type is refused
     * loudly at registration (the Laravel twin of the bundle's compile-time
     * write-capability guard) — `Delete` needs no hydrator (nothing is hydrated), only a
     * persister, which the servability warmer holds it to. A resource-less type declares
     * no relations, so it never gets the relation or mutation routes an
     * `AbstractResource` does; its `{id}` uses the default single-segment requirement
     * (no resource to read an Id route pattern from).
     */
    private function addSerializerRoutes(Router $router, string $server, string $namePrefix, SerializerDescriptor $descriptor, bool $hasHydrator): void
    {
        $type = $descriptor->type;
        $collectionPath = '/' . $descriptor->uriType;
        $resourcePath = $collectionPath . '/{id}';
        $idRequirement = $this->idRequirementFor(null);

        $writes = \array_values(\array_intersect(
            [Operation::Create->value, Operation::Update->value],
            $descriptor->operations,
        ));
        if ($writes !== [] && !$hasHydrator) {
            throw new \LogicException(\sprintf(
                'The JSON:API type "%s" exposes a write operation (%s) but has no hydrator; '
                . 'register #[AsJsonApiHydrator(type: "%s")] or use an AbstractResource.',
                $type,
                \implode(', ', $writes),
                $type,
            ));
        }

        if ($descriptor->singleton) {
            $this->addSingletonRoutes($router, $server, $namePrefix, $type, $collectionPath, $descriptor->operations, relations: false);

            return;
        }

        if ($descriptor->exposes(Operation::FetchCollection)) {
            $this->configure($router->get($collectionPath, JsonApiController::class), $server, $type)
                ->name($namePrefix . $type . '.index');
        }

        if ($descriptor->exposes(Operation::Create)) {
            $this->configure($router->post($collectionPath, JsonApiController::class), $server, $type)
                ->name($namePrefix . $type . '.create');
        }

        if ($descriptor->exposes(Operation::FetchOne)) {
            $this->configure($router->get($resourcePath, JsonApiController::class), $server, $type)
                ->where('id', $idRequirement)
                ->name($namePrefix . $type . '.show');
        }

        if ($descriptor->exposes(Operation::Update)) {
            $this->configure($router->patch($resourcePath, JsonApiController::class), $server, $type)
                ->where('id', $idRequirement)
                ->name($namePrefix . $type . '.update');
        }

        if ($descriptor->exposes(Operation::Delete)) {
            $this->configure($router->delete($resourcePath, JsonApiController::class), $server, $type)
                ->where('id', $idRequirement)
                ->name($namePrefix . $type . '.delete');
        }
    }

    private function addResourceRoutes(Router $router, string $server, string $namePrefix, ResourceDescriptor $descriptor): void
    {
        if ($descriptor->singleton) {
            $this->addSingletonRoutes($router, $server, $namePrefix, $descriptor->type, '/' . $descriptor->uriType, $descriptor->operations, relations: true);

            return;
        }

        $type = $descriptor->type;
        $collectionPath = '/' . $descriptor->uriType;
        $resourcePath = $collectionPath . '/{id}';

        // The `{id}` requirement for THIS type: the reserved-`-actions` lookahead composed in
        // front of the type's own declared Id route pattern (uuid()/numeric()/matchAs()/… — or
        // the single-segment default), so a malformed id 404s exactly as the projected document
        // declares.
        $idRequirement = $this->idRequirementFor($descriptor->class);

        if ($descriptor->exposes(Operation::FetchCollection)) {
            $this->configure($router->get($collectionPath, JsonApiController::class), $server, $type)
                ->name($namePrefix . $type . '.index');
        }

        if ($descriptor->exposes(Operation::Create)) {
            $this->configure($router->post($collectionPath, JsonApiController::class), $server, $type)
                ->name($namePrefix . $type . '.create');
        }

        if ($descriptor->exposes(Operation::FetchOne)) {
            $this->configure($router->get($resourcePath, JsonApiController::class), $server, $type)
                ->where('id', $idRequirement)
                ->name($namePrefix . $type . '.show');
        }

        if ($descriptor->exposes(Operation::Update)) {
            $this->configure($router->patch($resourcePath, JsonApiController::class), $server, $type)
                ->where('id', $idRequirement)
                ->name($namePrefix . $type . '.update');
        }

        if ($descriptor->exposes(Operation::Delete)) {
            $this->configure($router->delete($resourcePath, JsonApiController::class), $server, $type)
                ->where('id', $idRequirement)
                ->name($namePrefix . $type . '.delete');
        }

        // The two parametric relation GET routes, emitted for any fetchable-by-id resource.
        // The relationship-linkage route is registered FIRST (its literal `relationships`
        // segment) so the related route's `{relationship}` never captures it.
        if ($descriptor->exposes(Operation::FetchOne)) {
            $this->configure($router->get($resourcePath . '/relationships/{relationship}', JsonApiController::class), $server, $type)
                ->where('id', $idRequirement)
                ->defaults(TargetResolver::RELATIONSHIP_ENDPOINT_ATTRIBUTE, true)
                ->name($namePrefix . $type . '.relationship.show');

            $this->configure($router->get($resourcePath . '/{relationship}', JsonApiController::class), $server, $type)
                ->where('id', $idRequirement)
                ->name($namePrefix . $type . '.related.show');
        }

        // The three parametric relationship-MUTATION routes, emitted for any writable
        // resource; the handler enforces per-relation exposure (404) + the mutability flags (403).
        if ($descriptor->exposes(Operation::Update)) {
            $relationshipPath = $resourcePath . '/relationships/{relationship}';

            $this->configure($router->patch($relationshipPath, JsonApiController::class), $server, $type)
                ->where('id', $idRequirement)
                ->defaults(TargetResolver::RELATIONSHIP_ENDPOINT_ATTRIBUTE, true)
                ->name($namePrefix . $type . '.relationship.update');

            $this->configure($router->post($relationshipPath, JsonApiController::class), $server, $type)
                ->where('id', $idRequirement)
                ->defaults(TargetResolver::RELATIONSHIP_ENDPOINT_ATTRIBUTE, true)
                ->name($namePrefix . $type . '.relationship.add');

            $this->configure($router->delete($relationshipPath, JsonApiController::class), $server, $type)
                ->where('id', $idRequirement)
                ->defaults(TargetResolver::RELATIONSHIP_ENDPOINT_ATTRIBUTE, true)
                ->name($namePrefix . $type . '.relationship.remove');
        }
    }

    /**
     * Emits a singleton type's routes at `/{uriType}` with no `{id}` segment: `GET` for
     * {@see Operation::FetchOne} and `PATCH` for {@see Operation::Update}, and for a
     * resource the relationship and related routes under that path. Discovery has already
     * refused a singleton exposing a collection fetch, a create or a delete, so nothing else
     * is emitted for the type, and a `POST` or `DELETE` on `/{uriType}` is the router's `405`.
     * Each route carries {@see TargetResolver::SINGLETON_ATTRIBUTE}, so the target resolver
     * builds a singleton target and resolves the caller's id.
     *
     * @param list<string> $operations the type's operation allow-list, as {@see Operation} case values
     */
    private function addSingletonRoutes(Router $router, string $server, string $namePrefix, string $type, string $path, array $operations, bool $relations): void
    {
        $fetches = \in_array(Operation::FetchOne->value, $operations, true);
        $updates = \in_array(Operation::Update->value, $operations, true);

        if ($fetches) {
            $this->configureSingleton($router->get($path, JsonApiController::class), $server, $type)
                ->name($namePrefix . $type . '.show');
        }

        if ($updates) {
            $this->configureSingleton($router->patch($path, JsonApiController::class), $server, $type)
                ->name($namePrefix . $type . '.update');
        }

        if (!$relations) {
            return;
        }

        $relationshipPath = $path . '/relationships/{relationship}';

        if ($fetches) {
            $this->configureSingleton($router->get($relationshipPath, JsonApiController::class), $server, $type)
                ->defaults(TargetResolver::RELATIONSHIP_ENDPOINT_ATTRIBUTE, true)
                ->name($namePrefix . $type . '.relationship.show');

            $this->configureSingleton($router->get($path . '/{relationship}', JsonApiController::class), $server, $type)
                ->name($namePrefix . $type . '.related.show');
        }

        if ($updates) {
            $this->configureSingleton($router->patch($relationshipPath, JsonApiController::class), $server, $type)
                ->defaults(TargetResolver::RELATIONSHIP_ENDPOINT_ATTRIBUTE, true)
                ->name($namePrefix . $type . '.relationship.update');

            $this->configureSingleton($router->post($relationshipPath, JsonApiController::class), $server, $type)
                ->defaults(TargetResolver::RELATIONSHIP_ENDPOINT_ATTRIBUTE, true)
                ->name($namePrefix . $type . '.relationship.add');

            $this->configureSingleton($router->delete($relationshipPath, JsonApiController::class), $server, $type)
                ->defaults(TargetResolver::RELATIONSHIP_ENDPOINT_ATTRIBUTE, true)
                ->name($namePrefix . $type . '.relationship.remove');
        }
    }

    /**
     * The reserved path segment custom actions hang off. It is a literal in every action
     * path and must never be captured as a resource `{id}`, so every `{id}`-carrying route's
     * id pattern excludes it via a leading negative lookahead anchored to the segment
     * boundary (`(?:/|$)` covers a mid-path `-actions/` and a trailing `-actions`).
     */
    private const string RESERVED_ACTIONS_SEGMENT = '-actions';

    /**
     * The single-segment `{id}` body a type with no declared Id route pattern uses —
     * Laravel's implicit placeholder regex (`[^/]+`), so an id still cannot span a `/`.
     */
    private const string DEFAULT_ID_BODY = '[^/]+';

    /**
     * The composed `{id}` requirement for the resource `$class`: the reserved-`-actions`
     * segment lookahead (so a collection-scope action `/{uriType}/-actions/{name}` is never
     * shadowed by the generic related route `/{uriType}/{id}/{relationship}` with `{id}` =
     * `-actions`) in front of the type's own declared Id route pattern (or the single-segment
     * default). Memoized per class so each resource is constructed at most once. The lookahead
     * is anchored to the segment boundary (`(?:/|$)` covers a mid-path `-actions/` and a
     * trailing `-actions`).
     *
     * @param class-string|null $class
     */
    private function idRequirementFor(?string $class): string
    {
        $key = $class ?? '';

        return $this->idRequirementCache[$key] ??= $this->composeIdRequirement($class);
    }

    /**
     * @param class-string|null $class
     */
    private function composeIdRequirement(?string $class): string
    {
        $pattern = $class !== null && $this->idPatternResolver !== null
            ? ($this->idPatternResolver)($class)
            : null;

        $body = $pattern !== null && $pattern !== '' ? '(?:' . $pattern . ')' : self::DEFAULT_ID_BODY;

        return '(?!' . self::RESERVED_ACTIONS_SEGMENT . '(?:/|$))' . $body;
    }

    /**
     * Emits the per-server Atomic Operations endpoint (`POST {path}`, opt-in). The route
     * carries the standard JSON:API defaults plus the atomic marker and — deliberately — NO
     * `_jsonapi_type`, so the {@see TargetResolver} returns null and the controller branches
     * on the marker to negotiate the atomic ext, parse `atomic:operations`, and run the batch.
     */
    private function addAtomicRoute(Router $router, string $server, string $namePrefix): void
    {
        if (!$this->atomicEnabled) {
            return;
        }

        $route = $this->withServerDefaults($router->post($this->atomicPath, JsonApiController::class), $server)
            ->defaults(TargetResolver::SERVER_ATTRIBUTE, $server)
            ->defaults(JsonApiRoute::MARKER, true)
            ->defaults(JsonApiController::ATOMIC_ATTRIBUTE, true)
            ->name($namePrefix . 'atomic_operations');
        if ($this->middleware !== []) {
            $route->middleware($this->middleware);
        }
    }

    /**
     * Refuses, at route-registration time, an Atomic Operations path that would silently
     * shadow a resource's collection-`POST` Create on the same server (both are `POST {path}`,
     * and the atomic route is emitted first). A no-op when the extension is disabled.
     */
    private function guardAtomicPathCollision(string $server): void
    {
        if (!$this->atomicEnabled) {
            return;
        }

        // Standalone-serializer types are guarded too: a hydrator-paired standalone type
        // can open a collection POST Create the atomic path would silently shadow, exactly
        // as a resource's.
        $descriptors = [
            ...$this->discovery->resourcesFor($server),
            ...$this->discovery->serializersFor($server),
        ];

        foreach ($descriptors as $descriptor) {
            if ($descriptor->singleton || '/' . $descriptor->uriType !== $this->atomicPath) {
                continue;
            }

            throw new \LogicException(\sprintf(
                'The Atomic Operations path "%s" collides with the collection path of the JSON:API type "%s" '
                . '(uriType "%s") on server "%s": both are served at "POST %s", so the type\'s Create would be '
                . 'silently shadowed. Change jsonapi.atomic_operations.path or the type\'s uriType so the two differ.',
                $this->atomicPath,
                $descriptor->type,
                $descriptor->uriType,
                $server,
                $this->atomicPath,
            ));
        }
    }

    /**
     * Emits the custom-action routes for `$server`, each under the reserved `-actions`
     * segment with the action's author-declared HTTP methods. The single `{action}` segment
     * is emitted as a **literal** (the action's own name), so two actions of the same
     * (type, scope) but different methods never collapse onto one parametric path:
     *  - resource scope: `/{uriType}/{id}/-actions/{name}` (the `{id}` is resolved to an
     *    entity before the handler runs, and carries the reserved-segment id exclusion);
     *  - collection scope: `/{uriType}/-actions/{name}` (no id).
     *
     * Each route carries `_jsonapi_type`, `_jsonapi_server`, the route marker, the action
     * name marker and the scope-name default the controller branches on.
     */
    private function addActionRoutes(Router $router, string $server, string $namePrefix): void
    {
        foreach ($this->discovery->actionsFor($server) as $action) {
            $resourceScope = $action->scope === ActionScope::Resource;
            // A singleton's actions are all resource-scoped and take no {id}: the caller's
            // resource is resolved per request.
            $singleton = $this->isSingleton($server, $action->type);

            $uriType = $this->uriTypeFor($server, $action->type);
            $path = $resourceScope && !$singleton
                ? \sprintf('/%s/{id}/%s/%s', $uriType, self::RESERVED_ACTIONS_SEGMENT, $action->path)
                : \sprintf('/%s/%s/%s', $uriType, self::RESERVED_ACTIONS_SEGMENT, $action->path);

            $route = $this->withServerDefaults($router->match($action->methods, $path, JsonApiController::class), $server)
                ->defaults(TargetResolver::TYPE_ATTRIBUTE, $action->type)
                ->defaults(TargetResolver::SERVER_ATTRIBUTE, $server)
                ->defaults(JsonApiRoute::MARKER, true)
                ->defaults(JsonApiController::ACTION_ATTRIBUTE, $action->path)
                ->defaults(JsonApiController::ACTION_SCOPE_ATTRIBUTE, $action->scope->name)
                ->middleware([ResponseHeadersMiddleware::class, ...$this->middleware])
                ->name(self::actionRouteName($action));

            $this->guardActionFilters($server, $action);

            if ($singleton) {
                $route->defaults(TargetResolver::SINGLETON_ATTRIBUTE, true);
            } elseif ($resourceScope) {
                // The resource-scope action's `{id}` carries the mount type's own declared Id
                // route pattern, so a malformed id 404s consistently with the CRUD routes.
                $route->where('id', $this->idRequirementFor($this->classFor($server, $action->type)));
            }
        }
    }

    /**
     * Fails registration when a collection action lists a filter its mount type does not
     * declare. Discovery has already rejected filters on a resource-scope action, but it
     * reads no resource, so the keys are checked here.
     */
    private function guardActionFilters(string $server, ActionDescriptor $action): void
    {
        if ($this->filterKeysResolver === null || !\is_array($action->filters) || $action->filters === []) {
            return;
        }

        $class = $this->classFor($server, $action->type);
        $keys = $class !== null ? ($this->filterKeysResolver)($class) : [];
        if ($keys === null) {
            return;
        }

        try {
            ActionDeclarations::validate($action->type, [new ActionMetadata($action, [])], $keys);
        } catch (\LogicException $e) {
            throw new \LogicException(\sprintf('The JSON:API action handler %s is declared incorrectly. %s', $action->handlerClass, $e->getMessage()), 0, $e);
        }
    }

    /**
     * The stable route name for a custom action: `{namePrefix}{name}` when the attribute
     * declared a `name` override, else `{namePrefix}{type}.action.{scope}.{path}` (mirroring
     * the bundle).
     */
    public static function actionRouteName(ActionDescriptor $descriptor): string
    {
        $namePrefix = $descriptor->server === ServerRegistry::DEFAULT_SERVER
            ? 'jsonapi.'
            : \sprintf('jsonapi.%s.', $descriptor->server);

        if ($descriptor->name !== null && $descriptor->name !== '') {
            return $namePrefix . $descriptor->name;
        }

        return \sprintf('%s%s.action.%s.%s', $namePrefix, $descriptor->type, \strtolower($descriptor->scope->name), $descriptor->path);
    }

    /**
     * The URI path segment for an action's mount type, read off the type's discovered
     * resource descriptor (its `uriType`), falling back to the type itself when the mount is
     * a bare type with no scanned resource on this server.
     */
    private function uriTypeFor(string $server, string $type): string
    {
        foreach ($this->discovery->resourcesFor($server) as $descriptor) {
            if ($descriptor->type === $type) {
                return $descriptor->uriType;
            }
        }

        return $type;
    }

    /**
     * Whether `$type` is a singleton on `$server`, declared by its resource or by its
     * standalone serializer.
     */
    private function isSingleton(string $server, string $type): bool
    {
        foreach ([...$this->discovery->resourcesFor($server), ...$this->discovery->serializersFor($server)] as $descriptor) {
            if ($descriptor->type === $type) {
                return $descriptor->singleton;
            }
        }

        return false;
    }

    /**
     * The resource class-string backing an action's mount type on `$server`, or `null` when
     * the mount is a bare type with no scanned resource (then the `{id}` uses the default
     * single-segment requirement).
     *
     * @return class-string|null
     */
    private function classFor(string $server, string $type): ?string
    {
        foreach ($this->discovery->resourcesFor($server) as $descriptor) {
            if ($descriptor->type === $type) {
                return $descriptor->class;
            }
        }

        return null;
    }

    /**
     * Stamps the JSON:API route defaults the target resolver + exception renderer read,
     * and pushes the {@see ResponseHeadersMiddleware} onto the route so the type's
     * declarative cache + deprecation/sunset headers are emitted post-controller
     * (the Laravel twin of the bundle's `kernel.response` listener). Middleware
     * referenced by class-string is `route:cache`-safe.
     */
    private function configure(Route $route, string $server, string $type): Route
    {
        return $this->withServerDefaults($route, $server)
            ->defaults(TargetResolver::TYPE_ATTRIBUTE, $type)
            ->defaults(TargetResolver::SERVER_ATTRIBUTE, $server)
            ->defaults(JsonApiRoute::MARKER, true)
            ->middleware([ResponseHeadersMiddleware::class, ...$this->middleware]);
    }

    private function configureSingleton(Route $route, string $server, string $type): Route
    {
        return $this->configure($route, $server, $type)->defaults(TargetResolver::SINGLETON_ATTRIBUTE, true);
    }

    /**
     * Applies the server's configured `route_defaults`, such as the value of a
     * placeholder in its prefix (`{tenant}/api`), which the OpenAPI `servers` entry uses
     * as the variable's default.
     */
    private function withServerDefaults(Route $route, string $server): Route
    {
        $defaults = $this->servers[$server]['route_defaults'] ?? [];
        foreach ($defaults as $key => $value) {
            $route->defaults((string) $key, $value);
        }

        return $route;
    }

    /**
     * The route-group attributes for a server, dropping empty prefix/middleware/domain so a
     * bare server config produces an unqualified group.
     *
     * @param array{prefix?: string, middleware?: list<string>|string, domain?: string|null, route_defaults?: array<string, string>, base_uri?: string|null, output_timezone?: string|null} $config
     *
     * @return array<string, mixed>
     */
    private function groupAttributes(array $config): array
    {
        $attributes = [];

        $prefix = $config['prefix'] ?? '';
        if (\is_string($prefix) && $prefix !== '') {
            $attributes['prefix'] = $prefix;
        }

        $middleware = $config['middleware'] ?? [];
        if ($middleware !== [] && $middleware !== '') {
            $attributes['middleware'] = $middleware;
        }

        $domain = $config['domain'] ?? null;
        if (\is_string($domain) && $domain !== '') {
            $attributes['domain'] = $domain;
        }

        return $attributes;
    }
}
