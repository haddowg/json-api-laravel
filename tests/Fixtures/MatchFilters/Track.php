<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\MatchFilters;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A track whose `mix` is the take it was last mixed from and `master` the take it was
 * mastered from.
 *
 * @property int    $id
 * @property string $title
 * @property ?int   $mix
 * @property ?int   $master
 * @property ?int   $album_id
 * @property ?int   $previous_id
 * @property ?int   $original_id
 */
final class Track extends Model
{
    protected $table = 'mf_tracks';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $guarded = [];

    /**
     * @return BelongsTo<Album, $this>
     */
    public function album(): BelongsTo
    {
        return $this->belongsTo(Album::class);
    }

    /**
     * The track played before this one.
     *
     * @return BelongsTo<Track, $this>
     */
    public function previous(): BelongsTo
    {
        return $this->belongsTo(self::class, 'previous_id');
    }

    /**
     * The recording this track is a take of.
     *
     * @return BelongsTo<Track, $this>
     */
    public function original(): BelongsTo
    {
        return $this->belongsTo(self::class, 'original_id');
    }
}
