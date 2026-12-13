<?php

declare(strict_types=1);

namespace Workbench\App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A ledger the before-commit suite checks, over Eloquent.
 *
 * @property int    $id
 * @property string $name
 */
final class BcLedger extends Model
{
    public $timestamps = false;

    protected $table = 'bc_ledgers';

    protected $guarded = [];

    /**
     * @return HasMany<BcEntry, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(BcEntry::class, 'bc_ledger_id');
    }
}
