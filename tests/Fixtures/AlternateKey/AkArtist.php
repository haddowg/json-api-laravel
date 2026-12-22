<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An artist keyed by an integer that albums point at, and seen by clients through its
 * unique `identifier`. The artist named `Hidden` is out of every read's scope.
 *
 * @property int    $id
 * @property string $identifier
 * @property string $name
 */
final class AkArtist extends Model
{
    protected $table = 'ak_artists';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $guarded = [];

    protected static function booted(): void
    {
        static::addGlobalScope(new HidesHiddenArtists());
    }

    /**
     * @return HasMany<AkAlbum, $this>
     */
    public function albums(): HasMany
    {
        return $this->hasMany(AkAlbum::class, 'artist_id')->orderBy('id');
    }
}
