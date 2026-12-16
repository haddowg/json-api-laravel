<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Serializer;

use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Serializer\RelationshipLoadStateInterface;

/**
 * A load state that reports every relation loaded, so every to-many renders its linkage
 * `data` on every read. Bind it as {@see RelationshipLoadStateInterface} to opt out of the
 * Eloquent load state the package binds by default:
 *
 *     $this->app->singleton(RelationshipLoadStateInterface::class, EveryRelationLoaded::class);
 */
final class EveryRelationLoaded implements RelationshipLoadStateInterface
{
    public function isRelationshipLoaded(mixed $model, RelationInterface $relation): bool
    {
        return true;
    }
}
