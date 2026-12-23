<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $title
 */
final class Episode extends Model
{
    use HasUuids;

    protected $table = 'ir_episodes';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $guarded = [];
}
