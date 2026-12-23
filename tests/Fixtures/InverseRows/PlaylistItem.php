<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A link row of a playlist, on the Eloquent provider and, unsaved, on the in-memory store. The
 * id column is a string, as it holds tracks' integer keys and episodes' uuids.
 *
 * @property int    $id
 * @property string $item_type
 * @property string $item_id
 */
final class PlaylistItem extends Model
{
    protected $table = 'ir_playlist_items';

    public $timestamps = false;

    /**
     * Declared, so the unsaved rows need no connection to format a date.
     */
    protected $dateFormat = 'Y-m-d H:i:s';

    /**
     * @var list<string>
     */
    protected $guarded = [];

    /**
     * @var array<string, string>
     */
    protected $casts = ['added_at' => 'immutable_datetime', 'position' => 'integer'];

    /**
     * @return BelongsTo<Playlist, $this>
     */
    public function playlist(): BelongsTo
    {
        return $this->belongsTo(Playlist::class, 'playlist_id');
    }

    /**
     * @return BelongsTo<Listener, $this>
     */
    public function addedBy(): BelongsTo
    {
        return $this->belongsTo(Listener::class, 'added_by_id');
    }
}
