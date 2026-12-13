<?php

declare(strict_types=1);

namespace Workbench\App\BeforeCommit;

/**
 * The in-memory twin of {@see \Workbench\App\Models\BcNote} and {@see \Workbench\App\Models\BcLoose}.
 */
final class BcNote
{
    public function __construct(
        public string $id = '',
        public string $body = '',
    ) {}
}
