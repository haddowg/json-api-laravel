<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\CursorTimes;

use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * Where a track comes in a set.
 */
final class CtCue extends Pivot
{
    protected $table = 'ct_cues';

    /**
     * @var array<string, string>
     */
    protected $casts = HoldsTimes::CASTS;
}
