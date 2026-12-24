<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A playlist, hidden by a global scope when private.
 *
 * @property int    $id
 * @property string $name
 */
final class Playlist extends Model
{
    use SoftDeletes;

    protected $table = 'ir_playlists';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $guarded = [];

    protected static function booted(): void
    {
        self::addGlobalScope('public', static fn(Builder $query): Builder => $query->where($query->getModel()->qualifyColumn('private'), false));
    }

    /**
     * @return HasMany<PlaylistItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(PlaylistItem::class, 'playlist_id');
    }

    /**
     * @return BelongsTo<Listener, $this>
     */
    public function curator(): BelongsTo
    {
        return $this->belongsTo(Listener::class, 'curator_id');
    }
}
