<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int    $id
 * @property string $name
 */
final class Listener extends Model
{
    protected $table = 'ir_listeners';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $guarded = [];
}
