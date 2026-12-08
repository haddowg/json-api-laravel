<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\ComputedRelations;

/**
 * The in-memory twin of {@see Account}.
 */
final class AccountRecord
{
    public function __construct(
        public string $id,
        public string $name,
        public ?TeamRecord $team = null,
    ) {}
}
