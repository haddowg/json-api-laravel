<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AtomicRefusal;

/**
 * The in-memory `memos` record.
 */
final class MemoRecord
{
    public function __construct(
        public string $id = '',
        public string $title = '',
        public ?DraftRecord $draft = null,
    ) {}
}
