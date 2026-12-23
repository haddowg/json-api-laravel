<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseKeys;

use Illuminate\Database\Eloquent\Model;

/**
 * @property mixed  $id
 * @property string $title
 */
final class Clip extends Model
{
    protected $table = 'ir_clips';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $guarded = [];
}
