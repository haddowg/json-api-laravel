<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

use Illuminate\Database\Eloquent\Model;

/**
 * A row whose model routes by `slug`, a column its resource's `Id` doesn't read.
 *
 * @property int    $id
 * @property string $slug
 */
final class AkSlugged extends Model
{
    protected $table = 'ak_slugged';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $guarded = [];

    public function getRouteKeyName(): string
    {
        return 'slug';
    }
}
