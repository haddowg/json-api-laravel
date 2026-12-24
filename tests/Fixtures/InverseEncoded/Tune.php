<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseEncoded;

use Illuminate\Database\Eloquent\Model;

final class Tune extends Model
{
    protected $table = 'ie_tunes';

    public $timestamps = false;
}
