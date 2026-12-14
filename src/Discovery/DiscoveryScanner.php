<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Discovery;

use haddowg\JsonApi\Exception\DescribedErrorInterface;
use haddowg\JsonApi\Hydrator\HydratorInterface;
use haddowg\JsonApi\OpenApi\Metadata\Accepted;
use haddowg\JsonApi\OpenApi\Metadata\ActionCreated;
use haddowg\JsonApi\OpenApi\Metadata\ActionDeclarations;
use haddowg\JsonApi\OpenApi\Metadata\ActionResource;
use haddowg\JsonApi\OpenApi\Metadata\MetaResult;
use haddowg\JsonApi\OpenApi\Metadata\NoContent;
use haddowg\JsonApi\OpenApi\Metadata\OperationResponseInterface;
use haddowg\JsonApi\OpenApi\Metadata\OperationType;
use haddowg\JsonApi\OpenApi\Metadata\RawResult;
use haddowg\JsonApi\OpenApi\Metadata\SeeOther;
use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\SingletonMisdeclared;
use haddowg\JsonApi\Resource\SingletonResourceInterface;
use haddowg\JsonApi\Response\MetaResponse;
use haddowg\JsonApi\Response\NoContentResponse;
use haddowg\JsonApi\Response\RawResponse;
use haddowg\JsonApi\Serializer\SerializerInterface;
use haddowg\JsonApiLaravel\Action\ActionDescriptor;
use haddowg\JsonApiLaravel\Action\ActionHandlerInterface;
use haddowg\JsonApiLaravel\Action\ActionInput;
use haddowg\JsonApiLaravel\Action\ActionScope;
use haddowg\JsonApiLaravel\Action\ConditionallyLinked;
use haddowg\JsonApiLaravel\Action\ForceDeleteAction;
use haddowg\JsonApiLaravel\Action\RestoreAction;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiAction;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiHydrator;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiSerializer;
use haddowg\JsonApiLaravel\DataPersister\DataPersisterInterface;
use haddowg\JsonApiLaravel\DataProvider\DataProviderInterface;
use haddowg\JsonApiLaravel\OpenApi\Metadata\ActionMetadata;
use haddowg\JsonApiLaravel\Operation\Operation;
use haddowg\JsonApiLaravel\Validation\ConstraintTranslatorInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * The Laravel-native replacement for the Symfony bundle's autoconfiguration +
 * compiler passes: a filesystem scan of the configured paths for
 * JSON:API capability classes.
 *
 * For each discovered class it reads only what a route/server needs, **statically**:
 * a resource's `type`/`uriType`/server assignment/operation allow-list come from its
 * static `$type`/`$uriType` and its optional {@see AsJsonApiResource} attribute, read
 * by reflection — the class is autoloaded but never instantiated (core's lazy
 * resolver constructs it via the container on first use).
 *
 * It also collects concrete {@see DataProviderInterface} / {@see DataPersisterInterface}
 * implementers so an application's own container-constructible SPI implementations are
 * registered by scanning too. (The reference in-memory provider is registered
 * explicitly through `JsonApi::provider()` since it carries seed data the container
 * cannot supply.)
 *
 * The scan also picks up the application's {@see DescribedErrorInterface} classes, so
 * its own error codes are catalogued in the generated OpenAPI document beside core's.
 * **Only the configured paths are walked**, which is what keeps that
 * safe: a described error reaches a published contract because someone put it where
 * discovery looks, or named it in `JsonApi::register()` — never because it happens to
 * exist. A test fixture stays a test fixture.
 */
final class DiscoveryScanner
{
    /**
     * Scans `$paths` (recursively) plus any `$explicitClasses`, returning the
     * discovered capability classes.
     *
     * @param list<string>       $paths           directories to scan (non-existent paths are skipped)
     * @param list<class-string> $explicitClasses classes registered directly via `JsonApi::register()`, scanned without a filesystem walk
     */
    public function scan(array $paths, array $explicitClasses = []): DiscoveryResult
    {
        $classes = $explicitClasses;
        foreach ($paths as $path) {
            foreach ($this->classesIn($path) as $class) {
                $classes[] = $class;
            }
        }

        /** @var array<class-string, true> $explicit */
        $explicit = \array_fill_keys($explicitClasses, true);

        /** @var array<class-string, true> $seen */
        $seen = [];
        $resources = [];
        $serializers = [];
        $hydrators = [];
        $providers = [];
        $persisters = [];
        $translators = [];
        $actions = [];
        $scannedErrors = [];
        $registeredErrors = [];

        foreach ($classes as $class) {
            if (isset($seen[$class])) {
                continue;
            }
            $seen[$class] = true;

            if (!\class_exists($class)) {
                continue;
            }

            $reflection = new \ReflectionClass($class);
            if ($reflection->isAbstract()) {
                continue;
            }

            // A described error is an exception, never a capability, so it is settled
            // first and on its own: the checks below all ask about serving a type.
            if ($reflection->implementsInterface(DescribedErrorInterface::class)) {
                /** @var class-string<DescribedErrorInterface> $class */
                if (isset($explicit[$class])) {
                    $registeredErrors[] = $class;
                } else {
                    $scannedErrors[] = $class;
                }

                continue;
            }

            if ($reflection->isSubclassOf(AbstractResource::class)) {
                $descriptor = $this->describeResource($reflection);
                if ($descriptor !== null) {
                    $resources[] = $descriptor;
                }

                continue;
            }

            // A standalone serializer is a SerializerInterface carrying #[AsJsonApiSerializer]
            // and no AbstractResource (checked above) — a type whose wire shape is hand-written
            // (the Laravel twin of the bundle's channel). A serializer-override class
            // (referenced from #[AsJsonApiResource(serializer:)]) carries no attribute and so is
            // never mis-classified here; it is resolved through its resource instead. The same
            // applies to the standalone hydrator (the decoupled write half): both attributes may
            // sit on ONE class implementing both interfaces, so the two checks are independent —
            // a dual-attribute class lands in both buckets.
            $standalone = false;
            if ($reflection->getAttributes(AsJsonApiSerializer::class) !== [] && $reflection->implementsInterface(SerializerInterface::class)) {
                $descriptor = $this->describeSerializer($reflection);
                if ($descriptor !== null) {
                    $serializers[] = $descriptor;
                }

                $standalone = true;
            }

            if ($reflection->getAttributes(AsJsonApiHydrator::class) !== [] && $reflection->implementsInterface(HydratorInterface::class)) {
                $descriptor = $this->describeHydrator($reflection);
                if ($descriptor !== null) {
                    $hydrators[] = $descriptor;
                }

                $standalone = true;
            }

            if ($standalone) {
                continue;
            }

            // A custom-action handler is a class carrying #[AsJsonApiAction] and
            // implementing ActionHandlerInterface — discovered by the same scan, no
            // AbstractResource sugar.
            if ($reflection->getAttributes(AsJsonApiAction::class) !== [] && $reflection->implementsInterface(ActionHandlerInterface::class)) {
                $actions[] = $this->describeAction($reflection);

                continue;
            }

            if ($reflection->implementsInterface(DataProviderInterface::class)) {
                $providers[] = $class;

                continue;
            }

            if ($reflection->implementsInterface(DataPersisterInterface::class)) {
                $persisters[] = $class;

                continue;
            }

            if ($reflection->implementsInterface(ConstraintTranslatorInterface::class)) {
                $translators[] = $class;
            }
        }

        // Synthesize the soft-delete restore/force-delete actions for every soft-deletable
        // resource, into the SAME actions bucket a discovered #[AsJsonApiAction] lands in — so
        // routing, dispatch, OpenAPI and the discovery cache all pick them up from one source
        // (Model B). Done here at scan time so the synthesized descriptors are captured by the
        // discovery snapshot and rebuilt identically under `route:cache`.
        foreach ($resources as $resource) {
            foreach ($this->synthesizeSoftDeleteActions($resource) as $action) {
                $actions[] = $action;
            }
        }

        $serializers = self::singletonSerializerOperations($serializers, $hydrators);

        self::guardRelatedOnlyMounts($resources, $actions);
        self::guardSingletons([...$resources, ...$serializers], $actions);
        self::guardActionDeclarations($actions);

        // Class-name order (case-insensitive, so a longer name is not split by a shorter
        // sibling) fixes the order the OpenAPI projection emits the error components in —
        // the rule core's own CoreErrorSource sorts by, and the one the Symfony bundle's
        // compiler pass applies to its scan, so the same set of classes documents in the
        // same order on either adapter. Explicitly registered classes follow in the order
        // they were named, which is the only order they have.
        \usort($scannedErrors, static fn(string $a, string $b): int => \strcasecmp($a, $b));

        return new DiscoveryResult(
            $resources,
            $providers,
            $persisters,
            $translators,
            $actions,
            $serializers,
            $hydrators,
            [...$scannedErrors, ...$registeredErrors],
        );
    }

    /**
     * Refuses an action mounted on a related-only type, which serves no endpoint of its own.
     *
     * @param list<ResourceDescriptor> $resources
     * @param list<ActionDescriptor>   $actions
     */
    private static function guardRelatedOnlyMounts(array $resources, array $actions): void
    {
        /** @var array<string, array<string, true>> $relatedOnly */
        $relatedOnly = [];
        foreach ($resources as $resource) {
            if ($resource->relatedOnly) {
                foreach ($resource->servers as $server) {
                    $relatedOnly[$server][$resource->type] = true;
                }
            }
        }

        foreach ($actions as $action) {
            if (isset($relatedOnly[$action->server][$action->type])) {
                throw new \LogicException(\sprintf(
                    'The JSON:API action "%s" on handler %s is mounted on type "%s", which is related-only and '
                    . 'serves no endpoint of its own. Mount the action on another type, or drop relatedOnly from "%s".',
                    $action->path,
                    $action->handlerClass,
                    $action->type,
                    $action->type,
                ));
            }
        }
    }

    /**
     * Whether `$class` declares its type a singleton through core's
     * {@see SingletonResourceInterface}, read statically.
     */
    private static function declaresSingleton(string $class): bool
    {
        return \is_a($class, SingletonResourceInterface::class, true) && $class::isSingleton();
    }

    /**
     * Refuses a singleton that can never serve a request: one that is also related-only,
     * or a resource class that doesn't override `resolveSingletonId()`, which core would
     * refuse anyway the first time it registers the type.
     *
     * @param class-string<AbstractResource> $class
     *
     * @throws \LogicException
     */
    private static function guardSingletonResolves(string $class, string $type, bool $relatedOnly): void
    {
        if ($relatedOnly) {
            throw new \LogicException(\sprintf(
                'The JSON:API type "%s" is a singleton and related-only; a singleton is served at its own path, so drop one.',
                $type,
            ));
        }

        if ($class::isSingleton()
            && (new \ReflectionMethod($class, 'resolveSingletonId'))->getDeclaringClass()->getName() === AbstractResource::class) {
            throw new \LogicException(\sprintf(
                'Resource "%s" is a singleton, so it must override resolveSingletonId() to name the caller\'s resource.',
                $class,
            ));
        }
    }

    /**
     * A singleton standalone serializer that declares no operations serves its fetch, and
     * its update when a hydrator is registered for the type.
     *
     * @param list<SerializerDescriptor> $serializers
     * @param list<HydratorDescriptor>   $hydrators
     *
     * @return list<SerializerDescriptor>
     */
    private static function singletonSerializerOperations(array $serializers, array $hydrators): array
    {
        $hydrated = [];
        foreach ($hydrators as $hydrator) {
            $hydrated[$hydrator->type] = true;
        }

        return \array_map(static fn(SerializerDescriptor $descriptor): SerializerDescriptor => $descriptor->singleton && $descriptor->operations === []
            ? new SerializerDescriptor(
                $descriptor->class,
                $descriptor->type,
                $descriptor->uriType,
                $descriptor->servers,
                isset($hydrated[$descriptor->type]) ? [Operation::FetchOne->value, Operation::Update->value] : [Operation::FetchOne->value],
                $descriptor->tags,
                $descriptor->extensions,
                $descriptor->operationExtensions,
                $descriptor->deprecatedOperations,
                true,
            )
            : $descriptor, $serializers);
    }

    /**
     * Refuses a singleton type that exposes a collection fetch, a create or a delete, or
     * that mounts a collection-scope action, through core's
     * {@see SingletonMisdeclared::assertExclusive()}.
     *
     * @param list<ResourceDescriptor|SerializerDescriptor> $types
     * @param list<ActionDescriptor>                        $actions
     */
    private static function guardSingletons(array $types, array $actions): void
    {
        foreach ($types as $descriptor) {
            if (!$descriptor->singleton) {
                continue;
            }

            $operations = [];
            foreach ($descriptor->operations as $operation) {
                $operations[] = OperationType::from($operation);
            }

            $collectionActions = [];
            foreach ($actions as $action) {
                if ($action->type === $descriptor->type && $action->scope === ActionScope::Collection && $descriptor->exposedOn($action->server)) {
                    $collectionActions[] = $action->path;
                }
            }

            SingletonMisdeclared::assertExclusive($descriptor->type, $operations, $collectionActions);
        }
    }

    /**
     * Runs core's {@see ActionDeclarations::validate()} over each type's actions on each
     * server, so a declaration the OpenAPI projection would reject fails at discovery rather
     * than when the document is first generated. The actions are added one at a time, so
     * the error names the handler class whose declaration made the set invalid.
     *
     * @param list<ActionDescriptor> $actions
     */
    private static function guardActionDeclarations(array $actions): void
    {
        /** @var array<string, array<string, list<ActionMetadata>>> $declared */
        $declared = [];
        foreach ($actions as $action) {
            $set = [...$declared[$action->server][$action->type] ?? [], new ActionMetadata($action, [])];

            try {
                ActionDeclarations::validate($action->type, $set);
            } catch (\LogicException|\InvalidArgumentException $e) {
                throw new \LogicException(\sprintf('The JSON:API action handler %s is declared incorrectly. %s', $action->handlerClass, $e->getMessage()), 0, $e);
            }

            $declared[$action->server][$action->type] = $set;
        }
    }

    /**
     * The synthesized soft-delete actions for a resource, or `[]` when it is not soft-deletable
     * ({@see \haddowg\JsonApiLaravel\Attribute\SoftDeletes}). Each enabled toggle
     * (`restore` / `forceDelete`) mints one resource-scope `POST` action per server the type is
     * exposed on, wired to the package-shipped generic handler and resolving its `{id}` through
     * the trashed-inclusive fetch. The `restore` action is exposed as a `trashed()`-conditional
     * `links` member ({@see RestoreAction} is {@see ConditionallyLinked}); `force-delete` is not
     * linked (destructive).
     *
     * @return list<ActionDescriptor>
     */
    private function synthesizeSoftDeleteActions(ResourceDescriptor $resource): array
    {
        $config = $resource->softDeletes;
        if ($config === null) {
            return [];
        }

        $actions = [];
        foreach ($resource->servers as $server) {
            if ($config['restore']) {
                $actions[] = new ActionDescriptor(
                    $resource->type,
                    $config['restorePath'],
                    ['POST'],
                    ActionScope::Resource,
                    ActionInput::None,
                    $resource->type,
                    $resource->type,
                    [['kind' => 'resource', 'ref' => $resource->type]],
                    $config['restoreAbility'],
                    RestoreAction::class,
                    $server,
                    asLink: true,
                    resolvesTrashed: true,
                    conditionallyLinked: true, // RestoreAction implements ConditionallyLinked (trashed()-gated link)
                );
            }

            if ($config['forceDelete']) {
                $actions[] = new ActionDescriptor(
                    $resource->type,
                    $config['forcePath'],
                    ['POST'],
                    ActionScope::Resource,
                    ActionInput::None,
                    $resource->type,
                    $resource->type,
                    [['kind' => 'nocontent', 'ref' => null]],
                    $config['forceAbility'],
                    ForceDeleteAction::class,
                    $server,
                    resolvesTrashed: true,
                    destructive: true,
                );
            }
        }

        return $actions;
    }

    /**
     * Builds a {@see SerializerDescriptor} from a standalone serializer's
     * {@see AsJsonApiSerializer} attribute, or `null` when it declares no non-empty
     * `type` (a misconfigured capability with no discoverable type — skipped rather than
     * fatal). The URI segment defaults to the type (the bundle's descriptor rule); the
     * operation allow-list is taken verbatim — **empty stays empty** (serialize-only, no
     * endpoints), the deliberate asymmetry against an `AbstractResource`.
     *
     * @param \ReflectionClass<object> $reflection
     */
    private function describeSerializer(\ReflectionClass $reflection): ?SerializerDescriptor
    {
        /** @var AsJsonApiSerializer $attribute */
        $attribute = $reflection->getAttributes(AsJsonApiSerializer::class)[0]->newInstance();

        if ($attribute->type === '') {
            return null;
        }

        /** @var class-string<SerializerInterface> $class */
        $class = $reflection->getName();
        $singleton = self::declaresSingleton($class);

        return new SerializerDescriptor(
            $class,
            $attribute->type,
            $attribute->type,
            $this->capabilityServers($attribute->server),
            \array_values(\array_map(static fn(Operation $op): string => $op->value, $attribute->operations)),
            \array_values($attribute->tags),
            $attribute->extensions,
            $attribute->operationExtensions,
            $attribute->deprecatedOperations,
            $singleton,
        );
    }

    /**
     * Builds a {@see HydratorDescriptor} from a standalone hydrator's
     * {@see AsJsonApiHydrator} attribute, or `null` when it declares no non-empty `type`
     * (a misconfigured capability with no discoverable type — skipped rather than fatal).
     * A hydrator carries no operation allow-list of its own: endpoints are opened by the
     * paired serializer's allow-list, which the hydrator's presence makes write-legal.
     *
     * @param \ReflectionClass<object> $reflection
     */
    private function describeHydrator(\ReflectionClass $reflection): ?HydratorDescriptor
    {
        /** @var AsJsonApiHydrator $attribute */
        $attribute = $reflection->getAttributes(AsJsonApiHydrator::class)[0]->newInstance();

        if ($attribute->type === '') {
            return null;
        }

        /** @var class-string<HydratorInterface> $class */
        $class = $reflection->getName();

        return new HydratorDescriptor(
            $class,
            $attribute->type,
            $this->capabilityServers($attribute->server),
        );
    }

    /**
     * The server name(s) a standalone capability is exposed on: the attribute's `server`
     * (a single name or a list), defaulting to the implicit `default` server.
     *
     * @param string|list<string>|null $server
     *
     * @return list<string>
     */
    private function capabilityServers(string|array|null $server): array
    {
        if ($server === null) {
            return ['default'];
        }

        if (\is_string($server)) {
            return [$server];
        }

        return \array_values($server);
    }

    /**
     * Builds a {@see ResourceDescriptor} from a resource class's static declaration,
     * or `null` when the class declares no non-empty `type` (a misconfigured resource
     * with no discoverable type — skipped rather than fatal).
     *
     * @param \ReflectionClass<AbstractResource> $reflection
     */
    private function describeResource(\ReflectionClass $reflection): ?ResourceDescriptor
    {
        $attribute = $this->attribute($reflection);

        $staticType = $reflection->getStaticPropertyValue('type', '');
        $type = \is_string($staticType) ? $staticType : '';
        if ($attribute !== null && $attribute->type !== null) {
            $type = $attribute->type;
        }
        if ($type === '') {
            return null;
        }

        $staticUriType = $reflection->getStaticPropertyValue('uriType', '');
        $uriType = \is_string($staticUriType) && $staticUriType !== '' ? $staticUriType : $type;

        /** @var class-string<AbstractResource> $class */
        $class = $reflection->getName();
        $serializer = $this->overrideClass($attribute?->serializer, SerializerInterface::class, 'serializer', $class);

        // Core reads a singleton from the resource class, or from the serializer that
        // renders it, without building either; so does discovery.
        $singleton = self::declaresSingleton($class) || ($serializer !== null && self::declaresSingleton($serializer));
        if ($singleton) {
            self::guardSingletonResolves($class, $type, $attribute !== null && $attribute->relatedOnly);
        }

        return new ResourceDescriptor(
            $class,
            $type,
            $uriType,
            $this->servers($attribute),
            $this->operations($attribute, $singleton),
            $attribute?->policy,
            $attribute !== null ? $attribute->abilities : [],
            $this->headers($attribute),
            $attribute !== null ? \array_values($attribute->tags) : [],
            $serializer,
            $this->overrideClass($attribute?->hydrator, HydratorInterface::class, 'hydrator', $class),
            $this->modelClass($attribute?->model, $class),
            $this->responses($attribute),
            $this->softDeletes($attribute),
            $attribute !== null ? $attribute->extensions : [],
            $attribute !== null ? $attribute->operationExtensions : [],
            $attribute?->singular !== null ? \trim($attribute->singular) : null,
            $attribute !== null ? $attribute->deprecatedOperations : [],
            $attribute !== null && $attribute->relatedOnly,
            $singleton,
            $attribute === null || $attribute->atomic,
        );
    }

    /**
     * Projects a resource's {@see \haddowg\JsonApiLaravel\Attribute\SoftDeletes} config into the
     * scalar shape the {@see ResourceDescriptor} carries (kept as scalars so the discovery
     * snapshot stays `var_export`-able), or `null` when the type is not soft-deletable. The
     * scanner reads it in {@see synthesizeSoftDeleteActions()} to mint the restore/force-delete
     * actions.
     *
     * @return array{restore: bool, forceDelete: bool, restoreAbility: string, forceAbility: string, restorePath: string, forcePath: string}|null
     */
    private function softDeletes(?AsJsonApiResource $attribute): ?array
    {
        $config = $attribute?->softDeletes;
        if ($config === null) {
            return null;
        }

        return [
            'restore' => $config->restore,
            'forceDelete' => $config->forceDelete,
            'restoreAbility' => $config->restoreAbility,
            'forceAbility' => $config->forceAbility,
            'restorePath' => $config->restorePath,
            'forcePath' => $config->forcePath,
        ];
    }

    /**
     * Projects the attribute's per-operation response overrides into the scalar
     * `{operation => [{status, jobType}, …]}` map the {@see ResourceDescriptor} carries —
     * kept as scalars so the discovery snapshot stays `var_export`-able. Only an
     * operation the attribute actually overrides appears; every other operation keeps its
     * default in {@see \haddowg\JsonApiLaravel\OpenApi\Metadata\TypeMetadata::responsesFor()}.
     *
     * @return array<string, list<array{status: int, jobType: string|null}>>
     */
    private function responses(?AsJsonApiResource $attribute): array
    {
        if ($attribute === null) {
            return [];
        }

        $projected = [];
        foreach ([
            Operation::FetchCollection->value => $attribute->fetchCollection,
            Operation::FetchOne->value => $attribute->fetchOne,
            Operation::Create->value => $attribute->create,
            Operation::Update->value => $attribute->update,
            Operation::Delete->value => $attribute->delete,
        ] as $operation => $responses) {
            if ($responses === []) {
                continue;
            }

            $projected[$operation] = \array_map(
                static fn(OperationResponseInterface $response): array => [
                    'status' => $response->status(),
                    'jobType' => $response->jobType(),
                ],
                $responses,
            );
        }

        return $projected;
    }

    /**
     * Validates a `#[AsJsonApiResource(model:)]` class-string: the named class
     * must exist and extend Eloquent's {@see Model}, so a typo'd or mis-typed mapping fails
     * discovery loudly instead of surfacing as a runtime provider error — the Laravel twin
     * of the bundle `DoctrineEntityMapPass`'s missing-entity guard.
     *
     * @return class-string<Model>|null
     */
    private function modelClass(?string $model, string $resource): ?string
    {
        if ($model === null) {
            return null;
        }

        if (!\class_exists($model) || !\is_a($model, Model::class, true)) {
            throw new \LogicException(\sprintf(
                'The model "%s" declared by #[AsJsonApiResource] on "%s" must be an Eloquent model class (extending %s).',
                $model,
                $resource,
                Model::class,
            ));
        }

        return $model;
    }

    /**
     * Validates a `#[AsJsonApiResource(serializer:/hydrator:)]` override class-string:
     * the named class must exist and implement its core contract, so a typo'd
     * or mis-typed override fails discovery loudly instead of surfacing as a runtime
     * resolver error — the Laravel twin of the bundle compiler pass's guard. The
     * "registered service" half of that guard has no equivalent here: Laravel's container
     * constructs any concrete class, resolving bound constructor dependencies as it goes.
     *
     * @template T of object
     *
     * @param class-string<T> $contract
     *
     * @return class-string<T>|null
     */
    private function overrideClass(?string $override, string $contract, string $concern, string $resource): ?string
    {
        if ($override === null) {
            return null;
        }

        if (!\class_exists($override) || !\is_a($override, $contract, true)) {
            throw new \LogicException(\sprintf(
                'The %s "%s" declared by #[AsJsonApiResource] on "%s" must be a class implementing %s.',
                $concern,
                $override,
                $resource,
                $contract,
            ));
        }

        return $override;
    }

    /**
     * Projects a resource's declarative response-header config into the scalar
     * `{cache, cache_operations, deprecation}` shape the
     * {@see \haddowg\JsonApiLaravel\Http\ResponseHeadersRegistry} consumes (kept as
     * scalars so the discovery snapshot stays cacheable). The `#[AsJsonApiResource]`
     * `cacheHeaders` map's optional nested `operations` key is lifted out to
     * `cache_operations`; the `deprecation`/`sunset`/`sunsetLink` params fold into a
     * single `deprecation` sub-map. A resource declaring none contributes `[]`.
     *
     * @return array{cache?: array<string, mixed>, cache_operations?: array<string, array<string, mixed>>, deprecation?: array<string, mixed>}
     */
    private function headers(?AsJsonApiResource $attribute): array
    {
        if ($attribute === null) {
            return [];
        }

        $headers = [];

        $cache = $attribute->cacheHeaders;
        if ($cache !== []) {
            $operations = $cache['operations'] ?? null;
            unset($cache['operations']);

            if ($cache !== []) {
                $headers['cache'] = $cache;
            }
            if (\is_array($operations) && $operations !== []) {
                /** @var array<string, array<string, mixed>> $operations */
                $headers['cache_operations'] = $operations;
            }
        }

        if ($attribute->deprecation !== null || $attribute->sunset !== null || $attribute->sunsetLink !== null) {
            $headers['deprecation'] = [
                'deprecation' => $attribute->deprecation,
                'sunset' => $attribute->sunset,
                'sunset_link' => $attribute->sunsetLink,
            ];
        }

        return $headers;
    }

    /**
     * Builds an {@see ActionDescriptor} from a custom-action handler's
     * {@see AsJsonApiAction} attribute: a Document action must name its `inputType`, any
     * other mode reads the mount `type`, the declared `responds` set is flattened to its cacheable
     * `{kind, ref}` scalar form, and `outputType` is resolved to the serializer type the
     * handler's responses render through — the declared `resource` (200-document)
     * response's type when one is present, else the `created` (201-document) one's, else
     * the mount type.
     *
     * @param \ReflectionClass<object> $reflection
     */
    private function describeAction(\ReflectionClass $reflection): ActionDescriptor
    {
        /** @var AsJsonApiAction $attribute */
        $attribute = $reflection->getAttributes(AsJsonApiAction::class)[0]->newInstance();

        $this->guardActionHandlerOutput($reflection, $attribute);

        $serializerType = null;
        $createdType = null;
        $responds = [];
        foreach ($attribute->responds as $response) {
            if ($response instanceof ActionResource) {
                $serializerType = $response->bodyType();
                $responds[] = ['kind' => 'resource', 'ref' => $response->bodyType()];
            } elseif ($response instanceof ActionCreated) {
                $createdType ??= $response->bodyType();
                $responds[] = ['kind' => 'created', 'ref' => $response->bodyType()];
            } elseif ($response instanceof Accepted) {
                $responds[] = ['kind' => 'accepted', 'ref' => $response->jobType()];
            } elseif ($response instanceof MetaResult) {
                $responds[] = ['kind' => 'meta', 'ref' => null];
            } elseif ($response instanceof NoContent) {
                $responds[] = ['kind' => 'nocontent', 'ref' => null];
            } elseif ($response instanceof SeeOther) {
                $responds[] = ['kind' => 'seeother', 'ref' => null, ...\array_filter(
                    ['description' => $response->description, 'mediaType' => $response->mediaType],
                    static fn(?string $value): bool => $value !== null,
                )];
            } elseif ($response instanceof RawResult) {
                $responds[] = ['kind' => 'raw', 'ref' => $response->essence()];
            }
        }
        \assert($responds !== []);
        $serializerType ??= $createdType ?? $attribute->type;

        /** @var class-string<ActionHandlerInterface> $handlerClass */
        $handlerClass = $reflection->getName();

        // A Document action names the type its request document holds; the mount type
        // would validate the body as a full create of it.
        $declaresInputType = $attribute->inputType !== null && $attribute->inputType !== '';
        if ($attribute->input === ActionInput::Document && !$declaresInputType) {
            throw new \LogicException(\sprintf(
                'The JSON:API action "%s" on type "%s", handled by "%s", takes input: ActionInput::Document but '
                . 'declares no inputType. Set inputType to the type its request document holds, for example a '
                . 'type declared #[AsJsonApiResource(relatedOnly: true)].',
                $attribute->path,
                $attribute->type,
                $handlerClass,
            ));
        }

        // A media type read as a Document names its type the same way.
        if (!$declaresInputType) {
            foreach ($attribute->acceptedInputs() as $mediaType => $input) {
                if ($input === ActionInput::Document) {
                    throw new \LogicException(\sprintf(
                        'The JSON:API action "%s" on type "%s", handled by "%s", reads "%s" bodies as '
                        . 'ActionInput::Document but declares no inputType. Set inputType to the type its request '
                        . 'document holds, for example a type declared #[AsJsonApiResource(relatedOnly: true)].',
                        $attribute->path,
                        $attribute->type,
                        $handlerClass,
                        $mediaType,
                    ));
                }
            }
        }

        return new ActionDescriptor(
            $attribute->type,
            $attribute->path,
            $attribute->methods,
            $attribute->scope,
            $attribute->input,
            $declaresInputType ? (string) $attribute->inputType : $attribute->type,
            $serializerType,
            $responds,
            $attribute->ability,
            $handlerClass,
            $attribute->server ?? 'default',
            $attribute->name,
            $attribute->tags,
            $attribute->asLink,
            conditionallyLinked: \is_a($handlerClass, ConditionallyLinked::class, true),
            summary: $attribute->summary,
            description: $attribute->description,
            accepts: self::acceptedMediaTypes($attribute),
            readOnly: $attribute->readOnly,
            destructive: $attribute->destructive,
            idempotent: $attribute->idempotent,
            extensions: $attribute->extensions,
            scopes: $attribute->scopes,
            deprecated: $attribute->deprecated,
            filters: $attribute->filters,
        );
    }

    /**
     * An action's `accepts` declaration as `media type => ActionInput case name`.
     *
     * @return array<string, string>
     */
    private static function acceptedMediaTypes(AsJsonApiAction $attribute): array
    {
        return \array_map(static fn(ActionInput $input): string => $input->name, $attribute->acceptedInputs());
    }

    /**
     * Guards a discovered action handler's declared response set against its handler's
     * return type (the Laravel twin of the bundle's `ResourceLocatorPass::guardActionHandlerOutput`):
     * a handler whose `handle()` return type is narrowed to exactly {@see NoContentResponse}
     * must declare a `204` ({@see NoContent}) in its `responds`, and one narrowed to exactly
     * {@see MetaResponse} must declare a meta document ({@see MetaResult}) — so the generated
     * OpenAPI response can never drift from the shape the handler actually returns. A handler
     * that keeps the interface's union return type (or any other single non-narrowed type)
     * declares no single body shape, so it is not constrained here; discovery fails loudly
     * only on a genuine narrowing/declaration mismatch.
     *
     * @param \ReflectionClass<object> $reflection
     */
    private function guardActionHandlerOutput(\ReflectionClass $reflection, AsJsonApiAction $attribute): void
    {
        if (!$reflection->hasMethod('handle')) {
            return;
        }

        $returnType = $reflection->getMethod('handle')->getReturnType();
        if (!$returnType instanceof \ReflectionNamedType) {
            return;
        }

        $name = $returnType->getName();

        if ($name === NoContentResponse::class && !$this->respondsWith($attribute, NoContent::class)) {
            throw new \LogicException(\sprintf(
                'The JSON:API action "%s" on type "%s" has a handler (%s) returning NoContentResponse but its `responds` '
                . 'set declares no 204 (new NoContent()); a body-less action must declare it so the generated document advertises a 204.',
                $attribute->path,
                $attribute->type,
                $reflection->getName(),
            ));
        }

        if ($name === RawResponse::class && !$this->respondsWith($attribute, RawResult::class)) {
            throw new \LogicException(\sprintf(
                'The JSON:API action "%s" on type "%s" has a handler (%s) returning RawResponse but its `responds` set '
                . 'declares no raw result (new RawResult(\'text/csv\')); a raw body must be declared so the action can negotiate its media type.',
                $attribute->path,
                $attribute->type,
                $reflection->getName(),
            ));
        }

        if ($name === MetaResponse::class && !$this->respondsWith($attribute, MetaResult::class)) {
            throw new \LogicException(\sprintf(
                'The JSON:API action "%s" on type "%s" has a handler (%s) returning MetaResponse but its `responds` set '
                . 'declares no meta document (new MetaResult()); a meta-only action must declare it so the generated document advertises a meta document.',
                $attribute->path,
                $attribute->type,
                $reflection->getName(),
            ));
        }
    }

    /**
     * Whether the action's declared `responds` set contains a response of the given class.
     *
     * @param class-string $class
     */
    private function respondsWith(AsJsonApiAction $attribute, string $class): bool
    {
        foreach ($attribute->responds as $response) {
            if ($response instanceof $class) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param \ReflectionClass<AbstractResource> $reflection
     */
    private function attribute(\ReflectionClass $reflection): ?AsJsonApiResource
    {
        $attributes = $reflection->getAttributes(AsJsonApiResource::class);
        if ($attributes === []) {
            return null;
        }

        return $attributes[0]->newInstance();
    }

    /**
     * The server name(s) a resource is exposed on: the attribute's `server` (a single
     * name or a list), defaulting to the implicit `default` server.
     *
     * @return list<string>
     */
    private function servers(?AsJsonApiResource $attribute): array
    {
        $server = $attribute?->server;
        if ($server === null) {
            return ['default'];
        }

        if (\is_string($server)) {
            return [$server];
        }

        return \array_values($server);
    }

    /**
     * The exposed operations as {@see Operation} case-value strings: none for a
     * `relatedOnly` type, the attribute's `readOnly` shorthand (the two fetch operations), an explicit `operations`
     * allow-list, or — the default — all five operations. A singleton serves only fetch and
     * update, so its `readOnly` is fetch alone and its default is fetch and update.
     *
     * @return list<string>
     */
    private function operations(?AsJsonApiResource $attribute, bool $singleton = false): array
    {
        // A related-only type serves no endpoint of its own, so it has no operations.
        if ($attribute !== null && $attribute->relatedOnly) {
            return [];
        }

        if ($attribute !== null && $attribute->readOnly) {
            return $singleton ? [Operation::FetchOne->value] : [Operation::FetchCollection->value, Operation::FetchOne->value];
        }

        if ($attribute !== null && $attribute->operations !== []) {
            return \array_values(\array_map(static fn(Operation $op): string => $op->value, $attribute->operations));
        }

        if ($singleton) {
            return [Operation::FetchOne->value, Operation::Update->value];
        }

        return \array_map(static fn(Operation $op): string => $op->value, Operation::cases());
    }

    /**
     * The fully-qualified class names declared in the PHP files under `$path`
     * (recursively). A non-existent path yields none.
     *
     * @return list<class-string>
     */
    private function classesIn(string $path): array
    {
        if (!\is_dir($path)) {
            return [];
        }

        $classes = [];

        /** @var iterable<\SplFileInfo> $files */
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
        );

        foreach ($files as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $class = $this->classInFile($file->getPathname());
            if ($class !== null) {
                $classes[] = $class;
            }
        }

        return $classes;
    }

    /**
     * The fully-qualified name of the class/enum declared in `$file`, extracted by
     * tokenising the source (so the file is never executed to discover it), or `null`
     * when the file declares no top-level class.
     *
     * @return class-string|null
     */
    private function classInFile(string $file): ?string
    {
        $contents = @\file_get_contents($file);
        if ($contents === false) {
            return null;
        }

        $tokens = \token_get_all($contents);
        $namespace = '';
        $count = \count($tokens);

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!\is_array($token)) {
                continue;
            }

            if ($token[0] === \T_NAMESPACE) {
                $namespace = $this->readNamespace($tokens, $i);

                continue;
            }

            if ($token[0] === \T_CLASS && !$this->isAnonymousOrModifier($tokens, $i)) {
                $name = $this->readClassName($tokens, $i);
                if ($name === null) {
                    return null;
                }

                /** @var class-string $fqcn */
                $fqcn = $namespace === '' ? $name : $namespace . '\\' . $name;

                return $fqcn;
            }
        }

        return null;
    }

    /**
     * Reads the namespace name following a `T_NAMESPACE` token.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     */
    private function readNamespace(array $tokens, int $start): string
    {
        $namespace = '';
        $count = \count($tokens);

        for ($i = $start + 1; $i < $count; $i++) {
            $token = $tokens[$i];
            if ($token === ';' || $token === '{') {
                break;
            }

            if (\is_array($token) && \in_array($token[0], [\T_STRING, \T_NAME_QUALIFIED, \T_NS_SEPARATOR], true)) {
                $namespace .= $token[1];
            }
        }

        return \trim($namespace);
    }

    /**
     * Reads the class name (the `T_STRING` following the `T_CLASS` keyword).
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     */
    private function readClassName(array $tokens, int $start): ?string
    {
        $count = \count($tokens);

        for ($i = $start + 1; $i < $count; $i++) {
            $token = $tokens[$i];
            if (\is_array($token) && $token[0] === \T_STRING) {
                return $token[1];
            }
        }

        return null;
    }

    /**
     * Whether a `T_CLASS` token is NOT a named top-level class declaration, so the
     * scanner should skip it and keep looking for a real declaration later in the file.
     * Two forms carry a tell-tale preceding significant token:
     *  - `Foo::class` (a class-constant reference) — preceded by `::` (`T_DOUBLE_COLON`);
     *  - `new class extends … {}` (an anonymous class) — preceded by `new` (`T_NEW`),
     *    whose `readClassName()` would otherwise pick up the *parent* class name.
     * Declaration modifiers (`abstract`/`final`/`readonly class`) are NOT matched here —
     * those precede a real named declaration and must be read.
     *
     * @param list<array{0: int, 1: string, 2: int}|string> $tokens
     */
    private function isAnonymousOrModifier(array $tokens, int $index): bool
    {
        for ($i = $index - 1; $i >= 0; $i--) {
            $token = $tokens[$i];
            if (\is_array($token) && \in_array($token[0], [\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT], true)) {
                continue;
            }

            return \is_array($token) && \in_array($token[0], [\T_DOUBLE_COLON, \T_NEW], true);
        }

        return false;
    }
}
