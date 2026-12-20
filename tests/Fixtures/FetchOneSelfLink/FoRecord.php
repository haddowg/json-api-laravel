<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\FetchOneSelfLink;

/**
 * The in-memory witness's row, whichever of the three types it is.
 */
final class FoRecord
{
    public function __construct(
        public string $id = '',
        public string $body = '',
        public string $label = '',
        public ?self $stamp = null,
        public ?self $note = null,
    ) {}
}
