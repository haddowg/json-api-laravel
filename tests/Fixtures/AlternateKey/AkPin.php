<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

use Illuminate\Database\Eloquent\Model;

/**
 * A pin of an artist, an album or a label, kept as a stored type and the item's
 * alternate key.
 *
 * @property int         $id
 * @property string|null $item_type
 * @property string|null $item_id
 */
final class AkPin extends Model
{
    protected $table = 'ak_pins';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $guarded = [];
}
