<?php

declare(strict_types=1);

namespace Workbench\App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The resource the read-only relationship suite writes, over Eloquent.
 *
 * @property int      $id
 * @property string   $title
 * @property string   $author
 * @property int|null $partner_id
 * @property int|null $parent_id
 */
final class RoNote extends Model
{
    public $timestamps = false;

    protected $table = 'ro_notes';

    protected $guarded = [];

    protected $attributes = ['author' => 'system'];

    /**
     * @return BelongsTo<RoNote, $this>
     */
    public function partner(): BelongsTo
    {
        return $this->belongsTo(self::class, 'partner_id');
    }

    /**
     * @return HasMany<RoNote, $this>
     */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }
}
