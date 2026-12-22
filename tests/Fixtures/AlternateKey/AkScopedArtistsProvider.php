<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\Field\StoredIdForms;
use haddowg\JsonApiLaravel\DataProvider\AbstractDataProvider;
use haddowg\JsonApiLaravel\DataProvider\CollectionCriteria;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider;
use haddowg\JsonApiLaravel\DataProvider\RelatedBatch;

/**
 * An application's own provider for artists, over the Eloquent one, that also hides the
 * artist named `Cy`, and counts the reads it serves.
 *
 * @extends AbstractDataProvider<object>
 */
final class AkScopedArtistsProvider extends AbstractDataProvider
{
    /**
     * The relations each batch read, in order.
     *
     * @var list<string>
     */
    public array $batches = [];

    public int $fetches = 0;

    public function __construct(private readonly EloquentDataProvider $inner) {}

    public function supports(string $type): bool
    {
        return $type === 'ak-artists';
    }

    public function fetchOne(string $type, string $id): ?object
    {
        ++$this->fetches;
        $row = $this->inner->fetchOne($type, $id);

        return $row instanceof AkArtist && $row->name !== 'Cy' ? $row : null;
    }

    public function fetchCollection(string $type, CollectionCriteria $criteria): CollectionResult
    {
        return $this->inner->fetchCollection($type, $criteria);
    }

    public function fetchRelatedCollectionBatch(string $parentType, array $parents, RelationInterface $relation, CollectionCriteria $criteria, JsonApiRequestInterface $request): RelatedBatch
    {
        $this->batches[] = $relation->name();
        $batch = $this->inner->fetchRelatedCollectionBatch($parentType, $parents, $relation, $criteria, $request);
        $results = [];
        foreach ($parents as $parent) {
            // An album's wire id is its identifier, which the batch is keyed by.
            $wireId = $parent instanceof AkAlbum ? StoredIdForms::comparable($parent->identifier) : null;
            if ($wireId === null || !$batch->has($wireId)) {
                continue;
            }
            $items = $batch->for($wireId)->items;
            $results[$wireId] = new CollectionResult(\array_values(\array_filter(
                \is_array($items) ? $items : \iterator_to_array($items, false),
                static fn(mixed $row): bool => !$row instanceof AkArtist || $row->name !== 'Cy',
            )));
        }

        return new RelatedBatch($results);
    }
}
