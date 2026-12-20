<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\CreateLocation;

/**
 * The in-memory witness's note.
 */
final class ClNoteRecord
{
    public function __construct(
        public string $id = '',
        public string $body = '',
    ) {}
}
