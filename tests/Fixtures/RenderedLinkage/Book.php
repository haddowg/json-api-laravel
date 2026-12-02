<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\RenderedLinkage;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int    $id
 * @property int    $shelf_id
 * @property string $title
 *
 * @internal
 */
final class Book extends Model
{
    public $timestamps = false;

    protected $table = 'rl_books';

    protected $guarded = [];
}
