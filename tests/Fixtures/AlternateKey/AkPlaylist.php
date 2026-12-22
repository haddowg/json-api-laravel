<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A playlist whose entries are link rows holding each entry's primary key.
 *
 * @property int    $id
 * @property string $name
 */
final class AkPlaylist extends Model
{
    protected $table = 'ak_playlists';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $guarded = [];

    /**
     * @return HasMany<AkPlaylistEntry, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(AkPlaylistEntry::class, 'playlist_id')->orderBy('id');
    }
}
