<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\WriteNarrowing;

enum WnState: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
}
