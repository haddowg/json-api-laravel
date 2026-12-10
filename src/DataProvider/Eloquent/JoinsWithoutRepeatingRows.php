<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\DataProvider\Eloquent;

/**
 * Declares that every join a filter or sort arm adds to a query reaches at most one row per
 * row of the query, such as a join to the row a foreign key holds, so it never repeats a row.
 *
 * A list read selects its keys first, and a key query joining tables its relation doesn't
 * selects `DISTINCT` keys in case a join repeats a row. When every arm that joined the query
 * implements this, the keys query skips the `DISTINCT`. Implement it on an
 * {@see EloquentFilterArmInterface}, an {@see EloquentSortArmInterface} or a filter that
 * {@see AppliesToEloquentQueryBuilder}. A join that can repeat a row, declared this way, gives
 * pages that repeat a resource or come back short.
 */
interface JoinsWithoutRepeatingRows {}
