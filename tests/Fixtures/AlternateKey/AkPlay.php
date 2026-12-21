<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A play of an artist, an album or a label, kept as a stored type and the subject's
 * primary key, and the album it was played from.
 *
 * @property int         $id
 * @property string|null $subject_type
 * @property string|null $subject_id
 * @property int|null    $album_id
 */
final class AkPlay extends Model
{
    protected $table = 'ak_plays';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $guarded = [];

    /**
     * @return BelongsTo<AkAlbum, $this>
     */
    public function album(): BelongsTo
    {
        return $this->belongsTo(AkAlbum::class, 'album_id');
    }
}
