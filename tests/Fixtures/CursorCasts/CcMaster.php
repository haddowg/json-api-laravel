<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\CursorCasts;

use Illuminate\Database\Eloquent\Model;

/**
 * A row keyed by 16 bytes, read as a UUID object.
 */
final class CcMaster extends Model
{
    protected $table = 'cc_masters';

    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    /**
     * @var array<string, string>
     */
    protected $casts = ['id' => BytesCast::class];
}
