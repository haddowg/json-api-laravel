<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

use Illuminate\Database\Eloquent\Model;

/**
 * A venue keyed by an integer and seen through an encoded form of its unique `code`. The
 * venue named `Hidden` is out of every read's scope.
 *
 * @property int    $id
 * @property string $code
 * @property string $name
 */
final class AkVenue extends Model
{
    protected $table = 'ak_venues';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $guarded = [];

    protected static function booted(): void
    {
        static::addGlobalScope(new HidesHiddenArtists());
    }
}
