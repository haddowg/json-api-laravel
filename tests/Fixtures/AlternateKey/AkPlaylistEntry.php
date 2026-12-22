<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One entry of a playlist: a stored type and the entry's primary key.
 *
 * @property int    $id
 * @property int    $playlist_id
 * @property string $entry_type
 * @property string $entry_id
 */
final class AkPlaylistEntry extends Model
{
    protected $table = 'ak_playlist_entries';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $guarded = [];

    /**
     * @return BelongsTo<AkPlaylist, $this>
     */
    public function playlist(): BelongsTo
    {
        return $this->belongsTo(AkPlaylist::class, 'playlist_id');
    }
}
