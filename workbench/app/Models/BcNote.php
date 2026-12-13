<?php

declare(strict_types=1);

namespace Workbench\App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A note the before-commit suite writes, over Eloquent.
 *
 * @property int    $id
 * @property string $body
 */
final class BcNote extends Model
{
    public $timestamps = false;

    protected $table = 'bc_notes';

    protected $guarded = [];
}
