<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\ComputedRelations;

/**
 * The in-memory twin of {@see Entry}.
 */
final class EntryRecord
{
    public function __construct(
        public string $id,
        public string $label,
    ) {}
}
