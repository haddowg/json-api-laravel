<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\DataProvider\Eloquent;

use haddowg\JsonApi\Resource\Field\StoredIdForms;

/**
 * The column a partitioned page's rows are windowed by, qualified as the query reads it on
 * each row, and which requested values each stored key belongs to.
 *
 * @internal
 */
final readonly class PartitionColumn
{
    /**
     * The alias the join to a pivot table is read under.
     */
    public const string JOIN_ALIAS = 'jsonapi_partition';

    /**
     * The alias each row's partition key is selected as.
     */
    public const string KEY_ALIAS = 'jsonapi_partition_key';

    /**
     * The alias each row's partition total is selected as.
     */
    public const string TOTAL_ALIAS = 'jsonapi_partition_total';

    /**
     * @param string                      $column      the qualified column each row's key is read from
     * @param array<string, list<string>> $valuesByKey the requested values each comparable stored key belongs to
     */
    public function __construct(
        public string $column,
        public array $valuesByKey,
    ) {}

    /**
     * The form a stored key compares in, or null when it has none.
     */
    public static function comparable(mixed $stored): ?string
    {
        return \is_int($stored) || \is_string($stored) || $stored instanceof \Stringable ? StoredIdForms::comparable($stored) : null;
    }

    /**
     * The requested values `$stored` belongs to, or null when it matches none, which a caller
     * reads as a key it can't map back and answers another way.
     *
     * @return list<string>|null
     */
    public function valuesOf(mixed $stored): ?array
    {
        $key = self::comparable($stored);

        return $key === null ? null : $this->valuesByKey[$key] ?? null;
    }
}
