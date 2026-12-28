<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\CursorCasts;

use Illuminate\Database\Eloquent\Model;

final class CcTrack extends Model
{
    protected $table = 'cc_tracks';

    public $timestamps = false;

    /**
     * @var array<string, string>
     */
    protected $casts = HoldsCasts::CASTS;

    /**
     * An accessor that writes the title another way than its column does.
     */
    public function getTitleAttribute(?string $title): string
    {
        return $title === null ? 'none' : \strtoupper($title);
    }
}
