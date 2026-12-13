<?php

declare(strict_types=1);

namespace Workbench\App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An entry of a {@see BcLedger}, over Eloquent.
 *
 * @property int      $id
 * @property string   $kind
 * @property int|null $bc_ledger_id
 */
final class BcEntry extends Model
{
    public $timestamps = false;

    protected $table = 'bc_entries';

    protected $guarded = [];

    /**
     * @return BelongsTo<BcLedger, $this>
     */
    public function ledger(): BelongsTo
    {
        return $this->belongsTo(BcLedger::class, 'bc_ledger_id');
    }
}
