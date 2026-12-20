<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\WriteDescription;

/**
 * @internal
 */
final class Shelf
{
    /**
     * @param list<Volume> $volumes
     */
    public function __construct(
        public string $id = '',
        public string $label = '',
        public array $volumes = [],
        public ?Volume $featured = null,
    ) {}
}
