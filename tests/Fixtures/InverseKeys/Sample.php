<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseKeys;

use Illuminate\Database\Eloquent\Model;

/**
 * @property mixed  $id
 * @property string $title
 */
final class Sample extends Model
{
    protected $table = 'ir_samples';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $guarded = [];
}
