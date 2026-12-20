<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\FetchOneSelfLink;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A note on Eloquent.
 *
 * @property int    $id
 * @property string $body
 */
final class FoNote extends Model
{
    public $timestamps = false;

    protected $table = 'fo_notes';

    protected $guarded = [];

    /**
     * @return BelongsTo<FoStamp, $this>
     */
    public function stamp(): BelongsTo
    {
        return $this->belongsTo(FoStamp::class, 'stamp_id');
    }
}
