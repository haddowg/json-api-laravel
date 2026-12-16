<?php

declare(strict_types=1);

namespace Workbench\App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * A shelf of the member-move rule suite, over Eloquent.
 *
 * @property int    $id
 * @property string $name
 */
final class MrShelf extends Model
{
    public $timestamps = false;

    protected $table = 'mr_shelves';

    protected $guarded = [];

    /**
     * @return HasMany<MrBook, $this>
     */
    public function stock(): HasMany
    {
        return $this->hasMany(MrBook::class, 'stock_shelf_id');
    }

    /**
     * @return HasOne<MrBook, $this>
     */
    public function pick(): HasOne
    {
        return $this->hasOne(MrBook::class, 'pick_of_id');
    }
}
