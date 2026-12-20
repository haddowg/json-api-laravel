<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\FetchOneSelfLink;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A receipt on Eloquent.
 *
 * @property int    $id
 * @property string $body
 */
final class FoReceipt extends Model
{
    public $timestamps = false;

    protected $table = 'fo_receipts';

    protected $guarded = [];

    /**
     * @return BelongsTo<FoNote, $this>
     */
    public function note(): BelongsTo
    {
        return $this->belongsTo(FoNote::class, 'note_id');
    }
}
