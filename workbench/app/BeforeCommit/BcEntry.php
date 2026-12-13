<?php

declare(strict_types=1);

namespace Workbench\App\BeforeCommit;

/**
 * The in-memory twin of {@see \Workbench\App\Models\BcEntry}.
 */
final class BcEntry
{
    public function __construct(
        public string $id = '',
        public string $kind = '',
        public ?BcLedger $ledger = null,
    ) {}
}
