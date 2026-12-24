<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\CursorTimes;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

final class CtSet extends Model
{
    protected $table = 'ct_sets';

    public $timestamps = false;

    /**
     * @return BelongsToMany<CtTrack, $this, CtCue>
     */
    public function tracks(): BelongsToMany
    {
        return $this->belongsToMany(CtTrack::class, 'ct_cues', 'set_id', 'track_id')->using(CtCue::class)->withPivot(HoldsTimes::COLUMNS);
    }
}
