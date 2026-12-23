<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\DataProvider;

use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Server\Server;
use haddowg\JsonApiLaravel\Serializer\ProviderReadLoadState;

/**
 * Whether a relation's linkage `data` renders on a parent without an include, decided the way
 * core defers it. The include walk and the Relationship Queries window share it, so a relation
 * whose data renders is loaded and windowed alike.
 */
final class LinkageRendering
{
    /**
     * Whether `$relation`'s linkage `data` renders on `$entity` without an include: an eager
     * relation, or one with no links, always does; a lazy one when the load-state seam reports
     * it loaded, or there is no seam, as for the in-memory witness.
     */
    public static function rendersData(Server $server, object $entity, RelationInterface $relation): bool
    {
        if (!$relation->emitsDataOnlyWhenLoaded() || !self::rendersLinks($relation)) {
            return true;
        }

        // No parent holds an inverse relation, so a lazy one waits for an include.
        if (InverseRelations::reads($relation)) {
            return false;
        }

        $loadState = $server->relationshipLoadState();
        if ($loadState instanceof ProviderReadLoadState) {
            return $loadState->isLoadedOnModel($entity, $relation);
        }

        return $loadState === null || $loadState->isRelationshipLoaded($entity, $relation);
    }

    /**
     * Whether `$relation`'s relationship object carries links: it includes them and exposes an
     * endpoint for them to address. One without leaves its relationship nothing to render but
     * data.
     */
    public static function rendersLinks(RelationInterface $relation): bool
    {
        return $relation->includesLinks() && ($relation->exposesRelatedEndpoint() || $relation->exposesRelationshipEndpoint());
    }
}
