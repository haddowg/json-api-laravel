<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\CursorTimes;

use Illuminate\Database\Eloquent\Model;

final class CtTrack extends Model
{
    protected $table = 'ct_tracks';

    /**
     * @var array<string, string>
     */
    protected $casts = HoldsTimes::CASTS;
}
