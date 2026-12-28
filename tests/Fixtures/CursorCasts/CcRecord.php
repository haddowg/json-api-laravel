<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\CursorCasts;

use Illuminate\Database\Eloquent\Model;

/**
 * A row keyed by 16 bytes, which the model holds as they are.
 */
final class CcRecord extends Model
{
    protected $table = 'cc_masters';

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';
}
