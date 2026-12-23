<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseKeys;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property mixed  $id
 * @property string $title
 */
final class Mix extends Model
{
    use HasUuids;

    protected $table = 'ir_mixes';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $guarded = [];
}
