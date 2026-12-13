<?php

declare(strict_types=1);

namespace Workbench\App\BeforeCommit;

/**
 * The in-memory twin of {@see \Workbench\App\Models\BcLedger}.
 */
final class BcLedger
{
    public function __construct(
        public string $id = '',
        public string $name = '',
    ) {}
}
