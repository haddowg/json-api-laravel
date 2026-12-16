<?php

declare(strict_types=1);

namespace Workbench\App\MemberMoveRule;

/**
 * The in-memory twin of {@see \Workbench\App\Models\MrBook}.
 */
final class MrBook
{
    public function __construct(
        public string $id = '',
        public string $title = '',
        public ?MrShelf $shelf = null,
        public ?MrShelf $borrower = null,
        public ?MrShelf $featuredOn = null,
        public ?MrShelf $stockShelf = null,
        public ?MrShelf $pickOf = null,
    ) {}
}
