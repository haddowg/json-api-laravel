<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseKeys;

use haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows\Playlist;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A row linking a playlist to a sample by the sample's code, its alternate key.
 *
 * @property int    $id
 * @property string $kind
 * @property string $code
 */
final class SampleEntry extends Model
{
    protected $table = 'ir_sample_entries';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $guarded = [];

    /**
     * @return BelongsTo<Playlist, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(Playlist::class, 'owner_id');
    }
}
