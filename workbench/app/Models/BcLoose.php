<?php

declare(strict_types=1);

namespace Workbench\App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A row a persister writes without a transaction, over Eloquent.
 *
 * @property int    $id
 * @property string $body
 */
final class BcLoose extends Model
{
    public $timestamps = false;

    protected $table = 'bc_loose';

    protected $guarded = [];
}
