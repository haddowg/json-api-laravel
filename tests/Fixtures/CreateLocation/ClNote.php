<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\CreateLocation;

use Illuminate\Database\Eloquent\Model;

/**
 * A note on Eloquent.
 *
 * @property int    $id
 * @property string $body
 */
final class ClNote extends Model
{
    public $timestamps = false;

    protected $table = 'cl_notes';

    protected $guarded = [];
}
