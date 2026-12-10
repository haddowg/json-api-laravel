<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\DataProvider\Eloquent;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * An eager load of a to-many relation onto a page of parents that keeps, for each parent, the
 * rows it read, how many it read before a limit cut them, and the count a counted window read.
 *
 * @internal
 */
abstract class RelationWindow
{
    /**
     * @var \WeakMap<Model, array{rows: list<Model>, count: int, total: int}>|null
     */
    private ?\WeakMap $reads = null;

    /**
     * Loads `$eager` for `$models`, setting each parent's `$method` relation. With a `$limit`,
     * each parent keeps its first `$limit` rows. With `$rows`, each parent reads rows
     * `$offset + 1` to `$offset + $rows`, and `$counted` also counts its rows.
     *
     * @param Relation<Model, Model, *> $eager
     * @param list<Model>               $models
     *
     * @return list<Model>
     */
    abstract public function match(Relation $eager, array $models, string $method, ?int $limit = null, ?int $rows = null, int $offset = 0, bool $counted = false): array;

    /**
     * The rows {@see match()} kept for `$parent`, in order.
     *
     * @return list<Model>
     */
    public function keysOf(Model $parent): array
    {
        return $this->reads[$parent]['rows'] ?? [];
    }

    /**
     * How many rows {@see match()} read for `$parent`, before any limit cut them.
     */
    public function keysCount(Model $parent): int
    {
        return $this->reads[$parent]['count'] ?? 0;
    }

    /**
     * How many rows `$parent` holds, as a counted {@see match()} read it.
     */
    public function keysTotal(Model $parent): int
    {
        return $this->reads[$parent]['total'] ?? 0;
    }

    /**
     * Keeps what {@see match()} read for `$parent`.
     *
     * @param list<Model> $rows
     */
    protected function keep(Model $parent, array $rows, int $count, int $total): void
    {
        $this->reads ??= new \WeakMap();
        $this->reads[$parent] = ['rows' => $rows, 'count' => $count, 'total' => $total];
    }
}
