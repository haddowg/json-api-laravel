<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\CursorCasts;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

final class CcSet extends Model
{
    protected $table = 'cc_sets';

    public $timestamps = false;

    /**
     * @return BelongsToMany<CcTrack, $this, CcCue>
     */
    public function tracks(): BelongsToMany
    {
        return $this->belongsToMany(CcTrack::class, 'cc_cues', 'set_id', 'track_id')->using(CcCue::class)->withPivot(HoldsCasts::COLUMNS);
    }
}
