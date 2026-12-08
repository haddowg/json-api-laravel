<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\ComputedRelations;

/**
 * The in-memory twin of {@see Import}.
 */
final class ImportRecord
{
    /**
     * @param list<EntryRecord> $lines
     */
    public function __construct(
        public string $id,
        public string $title,
        public ?AccountRecord $createdBy = null,
        public ?AccountRecord $auditor = null,
        public array $lines = [],
    ) {}
}
