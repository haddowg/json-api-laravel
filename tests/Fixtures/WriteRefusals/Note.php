<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\WriteRefusals;

/**
 * A note with an owner and labels, stored in memory.
 *
 * @internal
 */
final class Note
{
    /**
     * @param list<object> $labels
     */
    public function __construct(
        public string $id = '',
        public string $title = '',
        public ?object $owner = null,
        public array $labels = [],
    ) {}
}
