<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * An album over the same rows, whose artist relation leaves out the artist named Ada, with
 * credits on a pivot keyed by primary keys and picks on a pivot holding the artists'
 * identifiers.
 *
 * @property int    $id
 * @property string $identifier
 * @property string $title
 */
final class AkCuratedAlbum extends Model
{
    protected $table = 'ak_albums';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $guarded = [];

    /**
     * @return BelongsTo<AkArtist, $this>
     */
    public function artist(): BelongsTo
    {
        return $this->belongsTo(AkArtist::class, 'artist_id')->where('name', '<>', 'Ada');
    }

    /**
     * @return BelongsToMany<AkArtist, $this>
     */
    public function credited(): BelongsToMany
    {
        return $this->belongsToMany(AkArtist::class, 'ak_album_credits', 'album_id', 'artist_id')->withPivot('role');
    }

    /**
     * @return BelongsToMany<AkArtist, $this>
     */
    public function picks(): BelongsToMany
    {
        return $this->belongsToMany(AkArtist::class, 'ak_album_picks', 'album_id', 'artist_identifier', 'id', 'identifier');
    }
}
