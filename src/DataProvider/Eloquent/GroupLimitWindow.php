<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\DataProvider\Eloquent;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Eloquent's own eager load, for a relation {@see KeysFirst} can't partition. A window becomes
 * Eloquent's group limit, and a counted window's totals come from `$totals`.
 *
 * @internal
 */
final class GroupLimitWindow extends RelationWindow
{
    /**
     * @param (\Closure(list<Model>): list<int>)|null $totals each matched parent's row count, by position
     */
    public function __construct(
        private readonly ?\Closure $totals = null,
    ) {}

    public function match(Relation $eager, array $models, string $method, ?int $limit = null, ?int $rows = null, int $offset = 0, bool $counted = false): array
    {
        // A parent that doesn't exist routes limit() to groupLimit(), partitioned by the
        // relation's existence compare key.
        if ($rows !== null) {
            if ($offset > 0) {
                $eager->getQuery()->offset($offset);
            }
            $eager->limit($rows);
        }

        $models = EagerMatch::run($eager, $models, $method);
        $totals = $counted && $this->totals !== null ? ($this->totals)($models) : [];

        foreach ($models as $position => $model) {
            $matched = $model->getRelation($method);
            $read = $matched instanceof EloquentCollection ? \array_values($matched->all()) : [];
            $this->keep($model, $limit !== null ? \array_slice($read, 0, $limit) : $read, \count($read), $totals[$position] ?? 0);
        }

        return $models;
    }
}
