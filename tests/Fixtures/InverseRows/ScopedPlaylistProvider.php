<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows;

use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApiLaravel\DataProvider\CollectionCriteria;
use haddowg\JsonApiLaravel\DataProvider\DataProviderInterface;
use haddowg\JsonApiLaravel\DataProvider\RelatedBatch;

/**
 * An application's own provider of playlists, which decorates another.
 *
 * @implements DataProviderInterface<object>
 */
final class ScopedPlaylistProvider implements DataProviderInterface
{
    /**
     * The reads and counts of the inverse relation it has answered.
     */
    public static int $relatedReads = 0;

    /**
     * @param DataProviderInterface<object> $inner
     */
    public function __construct(private readonly DataProviderInterface $inner) {}

    public function supports(string $type): bool
    {
        return $type === 'playlists';
    }

    public function fetchOne(string $type, string $id): ?object
    {
        return $this->inner->fetchOne($type, $id);
    }

    public function fetchCollection(string $type, CollectionCriteria $criteria): CollectionResult
    {
        return $this->inner->fetchCollection($type, $criteria);
    }

    public function fetchRelatedCollection(string $type, object $parent, RelationInterface $relation, CollectionCriteria $criteria, JsonApiRequestInterface $request): CollectionResult
    {
        self::$relatedReads += $relation->name() === 'playlists' ? 1 : 0;

        return $this->inner->fetchRelatedCollection($type, $parent, $relation, $criteria, $request);
    }

    public function fetchRelatedCollectionBatch(string $parentType, array $parents, RelationInterface $relation, CollectionCriteria $criteria, JsonApiRequestInterface $request): RelatedBatch
    {
        self::$relatedReads += $relation->name() === 'playlists' ? 1 : 0;

        return $this->inner->fetchRelatedCollectionBatch($parentType, $parents, $relation, $criteria, $request);
    }

    public function countRelated(string $parentType, array $parents, RelationInterface $relation, CollectionCriteria $criteria, JsonApiRequestInterface $request): array
    {
        self::$relatedReads += $relation->name() === 'playlists' ? 1 : 0;

        return $this->inner->countRelated($parentType, $parents, $relation, $criteria, $request);
    }

    public function relatedToOneMatches(string $type, object $related, RelationInterface $relation, CollectionCriteria $criteria, JsonApiRequestInterface $request): bool
    {
        return $this->inner->relatedToOneMatches($type, $related, $relation, $criteria, $request);
    }

    public function relatedToOneMatchesBatch(string $type, array $related, RelationInterface $relation, CollectionCriteria $criteria, JsonApiRequestInterface $request): array
    {
        return $this->inner->relatedToOneMatchesBatch($type, $related, $relation, $criteria, $request);
    }

    public function fetchRelationshipPivot(string $type, object $parent, RelationInterface $relation): array
    {
        return $this->inner->fetchRelationshipPivot($type, $parent, $relation);
    }
}
