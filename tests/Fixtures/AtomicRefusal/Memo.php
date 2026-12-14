<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AtomicRefusal;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The Eloquent model behind `memos`.
 *
 * @property int    $id
 * @property string $title
 */
final class Memo extends Model
{
    public $timestamps = false;

    protected $table = 'memos';

    protected $guarded = [];

    /**
     * @return BelongsTo<Draft, $this>
     */
    public function draft(): BelongsTo
    {
        return $this->belongsTo(Draft::class);
    }
}
