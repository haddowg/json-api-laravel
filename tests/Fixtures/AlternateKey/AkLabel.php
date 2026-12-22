<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

use Illuminate\Database\Eloquent\Model;

/**
 * A label whose id is its string primary key.
 *
 * @property string $id
 * @property string $name
 */
final class AkLabel extends Model
{
    protected $table = 'ak_labels';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $guarded = [];

    public $incrementing = false;

    protected $keyType = 'string';
}
