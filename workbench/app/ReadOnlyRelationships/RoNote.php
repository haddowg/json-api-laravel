<?php

declare(strict_types=1);

namespace Workbench\App\ReadOnlyRelationships;

/**
 * The in-memory twin of {@see \Workbench\App\Models\RoNote}.
 */
final class RoNote
{
    /**
     * @param list<RoNote> $children
     */
    public function __construct(
        public string $id = '',
        public string $title = '',
        public string $author = 'system',
        public ?RoNote $partner = null,
        public array $children = [],
    ) {}
}
