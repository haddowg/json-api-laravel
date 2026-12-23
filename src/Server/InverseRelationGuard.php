<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Server;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\SerializerResolverInterface;
use haddowg\JsonApi\Serializer\RelationInverseValidator;
use haddowg\JsonApiLaravel\Authorization\Authorizer;
use haddowg\JsonApiLaravel\DataPersister\DataPersisterRegistry;
use haddowg\JsonApiLaravel\DataProvider\DataProviderRegistry;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\InverseLinkRowRelation;
use haddowg\JsonApiLaravel\DataProvider\InverseRelations;

/**
 * Checks each relation a resource declares with `inverseOf()`, at route registration and
 * `jsonapi:optimize`: core's {@see RelationInverseValidator}, which counts a `view{Relation}`
 * method on the owner type's policy, or a Gate ability of that name, as a read permission the
 * forward relation enforces, and when the Eloquent provider serves the owners, that it can join
 * them from the link rows for a member that is a model.
 *
 * @internal
 */
final class InverseRelationGuard
{
    /**
     * @param \Closure(): DataProviderRegistry   $providers
     * @param \Closure(): ?DataPersisterRegistry $persisters
     * @param \Closure(): Authorizer             $authorizer
     */
    public function __construct(
        private readonly \Closure $providers,
        private readonly \Closure $persisters,
        private readonly \Closure $authorizer,
    ) {}

    /**
     * Whether `$resource` declares any inverse relation.
     */
    public static function applies(AbstractResource $resource): bool
    {
        foreach ($resource->allFields() as $field) {
            if ($field instanceof RelationInterface && InverseRelations::reads($field)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @throws \LogicException when an inverse relation can't be read, or shows what its forward relation restricts without saying so
     */
    public function check(SerializerResolverInterface $resolver, string $serverName, string $type, AbstractResource $resource): void
    {
        if (!self::applies($resource)) {
            return;
        }

        (new RelationInverseValidator(
            $resolver,
            fn(string $ownerType, RelationInterface $forward): bool => ($this->authorizer)()->conventionReadAbility($ownerType, $forward, $this->rowOf($ownerType), $serverName) !== null,
        ))->validate($type, $resource);

        foreach ($resource->allFields() as $relation) {
            if ($relation instanceof BelongsToMany && $relation->isInverse()) {
                $this->checkRows($type, $relation);
            }
        }
    }

    private function checkRows(string $type, BelongsToMany $relation): void
    {
        $rows = $relation->inverseLinkRows();
        $providers = ($this->providers)();
        $ownerType = $relation->relatedTypes()[0];
        if ($rows === null || !$providers->supportsType($ownerType)) {
            return;
        }

        $provider = $providers->forType($ownerType);
        $ownerClass = $provider instanceof EloquentDataProvider ? $provider->modelClassFor($ownerType) : null;
        if ($ownerClass === null) {
            return;
        }

        $problem = InverseLinkRowRelation::unreadable($rows, $ownerClass);
        if ($problem === null && !$this->servedByModel($providers, $type)) {
            $problem = \sprintf('no Eloquent model serves "%s", so there is no key to match its link rows by. Serve "%s" from a model, or "%s" from a provider that reads the relation for its parents.', $type, $type, $ownerType);
        }
        if ($problem !== null) {
            throw new \LogicException(\sprintf(
                'Relation "%s" on resource type "%s" is the inverse of "%s" on type "%s", which the Eloquent provider cannot read: %s',
                $relation->name(),
                $type,
                $relation->inverseOf(),
                $ownerType,
                $problem,
            ));
        }
    }

    /**
     * Whether a model serves `$type`. A provider of the application's own may, so only a
     * reference provider that holds no model is refused.
     */
    private function servedByModel(DataProviderRegistry $providers, string $type): bool
    {
        if (!$providers->supportsType($type)) {
            return true;
        }

        $provider = $providers->forType($type);

        return $provider instanceof EloquentDataProvider ? $provider->modelClassFor($type) !== null : $providers->scopingProviderFor($type) !== null;
    }

    /**
     * An unsaved row of `$type`, which only finds the policy its class is registered with.
     */
    private function rowOf(string $type): object
    {
        $providers = ($this->providers)();
        $provider = $providers->supportsType($type) ? $providers->forType($type) : null;
        $class = $provider instanceof EloquentDataProvider ? $provider->modelClassFor($type) : null;
        if ($class !== null) {
            return new $class();
        }

        $persisters = ($this->persisters)();

        return $persisters?->supportsType($type) === true ? $persisters->forType($type)->instantiate($type) : new \stdClass();
    }
}
