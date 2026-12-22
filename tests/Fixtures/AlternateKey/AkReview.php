<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

use Illuminate\Database\Eloquent\Model;

/**
 * A review, read from its artist through the foreign key holding the artist's primary key.
 *
 * @property int      $id
 * @property string   $body
 * @property int|null $artist_id
 */
final class AkReview extends Model
{
    protected $table = 'ak_reviews';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $guarded = [];
}
