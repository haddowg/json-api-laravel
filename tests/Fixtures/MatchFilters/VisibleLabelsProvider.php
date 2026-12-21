<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\MatchFilters;

use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApiLaravel\DataProvider\AbstractDataProvider;
use haddowg\JsonApiLaravel\DataProvider\CollectionCriteria;
use haddowg\JsonApiLaravel\DataProvider\FetchesManyInterface;
use haddowg\JsonApiLaravel\DataProvider\InMemoryDataProvider;

/**
 * Serves labels in memory, leaving hidden ones out of every read, as {@see Label}'s scope does.
 *
 * @extends AbstractDataProvider<object>
 */
final class VisibleLabelsProvider extends AbstractDataProvider implements FetchesManyInterface
{
    /**
     * @param array<array-key, LabelRecord> $labels
     */
    public function __construct(private readonly array $labels) {}

    public function supports(string $type): bool
    {
        return $type === 'mfLabels';
    }

    public function fetchOne(string $type, string $id): ?object
    {
        $label = $this->labels[$id] ?? null;

        return $label !== null && !$label->hidden ? $label : null;
    }

    public function fetchMany(string $type, array $ids): array
    {
        return \array_values(\array_filter(\array_map(fn(string $id): ?object => $this->fetchOne($type, $id), $ids)));
    }

    public function fetchCollection(string $type, CollectionCriteria $criteria): CollectionResult
    {
        return $this->visible()->fetchCollection($type, $criteria);
    }

    public function fetchRelatedCollection(string $relatedType, object $parent, RelationInterface $relation, CollectionCriteria $criteria, JsonApiRequestInterface $request): CollectionResult
    {
        return $this->visible()->fetchRelatedCollection($relatedType, $parent, $relation, $criteria, $request);
    }

    private function visible(): InMemoryDataProvider
    {
        return new InMemoryDataProvider('mfLabels', \array_filter($this->labels, static fn(LabelRecord $label): bool => !$label->hidden));
    }
}
