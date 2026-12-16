<?php

declare(strict_types=1);

namespace Workbench\App\MemberMoveRule;

/**
 * The in-memory twin of {@see \Workbench\App\Models\MrShelf}.
 */
final class MrShelf
{
    public function __construct(
        public string $id = '',
        public string $name = '',
    ) {}
}
