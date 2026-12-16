<?php

declare(strict_types=1);

namespace Workbench\App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A book of the member-move rule suite, over Eloquent.
 *
 * @property int      $id
 * @property string   $title
 * @property int|null $shelf_id
 * @property int|null $borrower_id
 * @property int|null $featured_on_id
 * @property int|null $stock_shelf_id
 * @property int|null $pick_of_id
 */
final class MrBook extends Model
{
    public $timestamps = false;

    protected $table = 'mr_books';

    protected $guarded = [];

    /**
     * @return BelongsTo<MrShelf, $this>
     */
    public function shelf(): BelongsTo
    {
        return $this->belongsTo(MrShelf::class, 'shelf_id');
    }

    /**
     * @return BelongsTo<MrShelf, $this>
     */
    public function borrower(): BelongsTo
    {
        return $this->belongsTo(MrShelf::class, 'borrower_id');
    }

    /**
     * @return BelongsTo<MrShelf, $this>
     */
    public function featuredOn(): BelongsTo
    {
        return $this->belongsTo(MrShelf::class, 'featured_on_id');
    }

    /**
     * @return BelongsTo<MrShelf, $this>
     */
    public function stockShelf(): BelongsTo
    {
        return $this->belongsTo(MrShelf::class, 'stock_shelf_id');
    }

    /**
     * @return BelongsTo<MrShelf, $this>
     */
    public function pickOf(): BelongsTo
    {
        return $this->belongsTo(MrShelf::class, 'pick_of_id');
    }
}
