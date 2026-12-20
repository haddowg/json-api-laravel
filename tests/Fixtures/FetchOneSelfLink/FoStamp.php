<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\FetchOneSelfLink;

use Illuminate\Database\Eloquent\Model;

/**
 * A stamp on Eloquent.
 *
 * @property int    $id
 * @property string $label
 */
final class FoStamp extends Model
{
    public $timestamps = false;

    protected $table = 'fo_stamps';

    protected $guarded = [];
}
