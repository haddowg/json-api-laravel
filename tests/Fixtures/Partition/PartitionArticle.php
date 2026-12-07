<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\Partition;

/**
 * An article the partitioned-page fixtures serve from memory.
 *
 * @internal
 */
final class PartitionArticle
{
    public function __construct(
        public string $id,
        public string $title,
        public string $category,
    ) {}
}
