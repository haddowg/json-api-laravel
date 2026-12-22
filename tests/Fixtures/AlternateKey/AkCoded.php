<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

use Illuminate\Database\Eloquent\Model;

/**
 * A row keyed by `code`, with no `id` column.
 *
 * @property string $code
 */
final class AkCoded extends Model
{
    protected $table = 'ak_coded';

    protected $primaryKey = 'code';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $guarded = [];
}
