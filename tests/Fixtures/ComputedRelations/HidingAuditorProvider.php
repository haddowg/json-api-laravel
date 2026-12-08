<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\ComputedRelations;

use haddowg\JsonApi\Collection\CollectionResult;
use haddowg\JsonApiLaravel\DataProvider\AbstractDataProvider;
use haddowg\JsonApiLaravel\DataProvider\CollectionCriteria;

/**
 * Serves `auditors`, hiding the ids it is given, without a query of its own. It keeps the base
 * class's empty related batch, so a target read off a parent is checked one id at a time.
 *
 * @extends AbstractDataProvider<object>
 */
final class HidingAuditorProvider extends AbstractDataProvider
{
    /**
     * @param list<string> $hidden
     */
    public function __construct(private readonly array $hidden) {}

    public function supports(string $type): bool
    {
        return $type === 'auditors';
    }

    public function fetchOne(string $type, string $id): ?object
    {
        return \in_array($id, $this->hidden, true) ? null : (object) ['id' => $id];
    }

    public function fetchCollection(string $type, CollectionCriteria $criteria): CollectionResult
    {
        return new CollectionResult([]);
    }
}
