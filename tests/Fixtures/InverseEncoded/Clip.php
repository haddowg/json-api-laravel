<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseEncoded;

use Illuminate\Database\Eloquent\Model;

final class Clip extends Model
{
    protected $table = 'ie_clips';

    public $timestamps = false;
}
