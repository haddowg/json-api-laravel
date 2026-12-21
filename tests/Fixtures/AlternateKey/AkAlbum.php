<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * An album whose default-named id is stored in its `identifier` alternate key.
 *
 * @property int         $id
 * @property string      $identifier
 * @property string      $title
 * @property int|null    $artist_id
 * @property string|null $label_id
 */
final class AkAlbum extends Model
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
        return $this->belongsTo(AkArtist::class, 'artist_id');
    }

    /**
     * @return BelongsTo<AkLabel, $this>
     */
    public function label(): BelongsTo
    {
        return $this->belongsTo(AkLabel::class, 'label_id');
    }

    /**
     * @return BelongsToMany<AkArtist, $this>
     */
    public function features(): BelongsToMany
    {
        return $this->belongsToMany(AkArtist::class, 'ak_album_features', 'album_id', 'artist_id');
    }
}
