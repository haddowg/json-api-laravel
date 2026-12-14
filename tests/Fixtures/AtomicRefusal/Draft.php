<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AtomicRefusal;

use Illuminate\Database\Eloquent\Model;

/**
 * The Eloquent model behind `drafts`.
 *
 * @property int    $id
 * @property string $title
 */
final class Draft extends Model
{
    public $timestamps = false;

    protected $table = 'drafts';

    protected $guarded = [];
}
