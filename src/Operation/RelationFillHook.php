<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Operation;

use haddowg\JsonApi\Hydrator\Relationship\ToManyRelationship;
use haddowg\JsonApi\Hydrator\Relationship\ToOneRelationship;
use haddowg\JsonApi\Resource\Field\HookedRelationInterface;
use haddowg\JsonApi\Resource\Field\Mode;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApiLaravel\DataPersister\Eloquent\WrittenRelations;
use Illuminate\Database\Eloquent\Model;

/**
 * Runs a relation's `fillUsing()` hook for a relationship write. A relation that declares one
 * owns how its linkage lands on the entity, so the write goes through core's hydrate path
 * instead of the persister's relationship seam.
 *
 * @internal
 */
final class RelationFillHook
{
    /**
     * Whether `$relation` declares a `fillUsing()` hook.
     */
    public static function declaredBy(RelationInterface $relation): bool
    {
        return $relation instanceof HookedRelationInterface && $relation->fillsValue();
    }

    /**
     * Applies `$linkage` to `$entity` through the hook and returns the entity it yields.
     */
    public static function apply(RelationInterface $relation, object $entity, ToOneRelationship|ToManyRelationship $linkage, Mode $mode): object
    {
        $result = $linkage instanceof ToManyRelationship
            ? $relation->applyToMany($entity, $linkage, $mode)
            : $relation->hydrateRelationship($entity, $linkage);

        $entity = \is_object($result) ? $result : $entity;

        self::noteWritten($relation, $entity);

        return $entity;
    }

    /**
     * Notes that the hook wrote a computed `$relation`, since nothing on the model shows it
     * and the write's response renders the linkage it set.
     */
    public static function noteWritten(RelationInterface $relation, object $entity): void
    {
        $method = $relation->column() ?? $relation->name();
        if ($entity instanceof Model && $relation instanceof HookedRelationInterface && $relation->fillsValue() && $relation->extractsValue() && !$entity->isRelation($method)) {
            WrittenRelations::mark($entity, $method);
        }
    }
}
