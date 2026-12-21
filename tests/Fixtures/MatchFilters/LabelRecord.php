<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\MatchFilters;

/**
 * The in-memory twin of {@see Label}.
 */
final class LabelRecord
{
    public function __construct(
        public string $id,
        public string $name,
        public bool $hidden = false,
    ) {}
}
