<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\DataProvider;

use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Field\HookedRelationInterface;
use haddowg\JsonApi\Resource\Field\RelationInterface;

/**
 * The values the `extractUsing()` closures of computed relations returned during one operation,
 * so each closure runs once per parent however many paths read it: the include preload, a
 * scoped to-one's check and a `?withCount` count. Any other relation is read as it is each time.
 *
 * {@see \haddowg\JsonApiLaravel\Serializer\RequestScopedRelationshipLinkage} forgets them when an
 * operation starts and before each render's preload, so a value a write changed is read again.
 */
final class ComputedRelationValues
{
    /**
     * @var \WeakMap<object, \WeakMap<RelationInterface, array{mixed}>>
     */
    private \WeakMap $values;

    public function __construct()
    {
        $this->values = new \WeakMap();
    }

    /**
     * Whether `$relation` takes its value from an `extractUsing()` closure.
     */
    public static function computes(RelationInterface $relation): bool
    {
        return $relation instanceof HookedRelationInterface && $relation->extractsValue();
    }

    /**
     * `$relation`'s value on `$parent`: a computed relation's closure runs on the first read and
     * its value is kept for the operation.
     */
    public function read(object $parent, RelationInterface $relation, JsonApiRequestInterface $request): mixed
    {
        if (!self::computes($relation)) {
            return $relation->readValue($parent, $request);
        }

        $values = $this->values[$parent] ?? null;
        if ($values === null) {
            /** @var \WeakMap<RelationInterface, array{mixed}> $values */
            $values = new \WeakMap();
            $this->values[$parent] = $values;
        }

        if (!isset($values[$relation])) {
            $value = $relation->readValue($parent, $request);
            // A generator can't be iterated twice, so it is kept as the list it yields.
            $values[$relation] = [$value instanceof \Generator ? \iterator_to_array($value, false) : $value];
        }

        return $values[$relation][0];
    }

    /**
     * Whether a computed `$relation`'s closure already ran on `$parent` this operation.
     */
    public function has(object $parent, RelationInterface $relation): bool
    {
        return isset($this->values[$parent][$relation]);
    }

    public function forget(): void
    {
        $this->values = new \WeakMap();
    }
}
