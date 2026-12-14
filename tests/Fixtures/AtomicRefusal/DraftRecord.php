<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AtomicRefusal;

/**
 * The in-memory `drafts` record.
 */
final class DraftRecord
{
    public function __construct(
        public string $id = '',
        public string $title = '',
    ) {}
}
