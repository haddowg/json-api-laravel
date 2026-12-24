<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseEncoded;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A row linking a mixtape to a clip, by its key or its wire id, or to a tune.
 */
final class MixtapeItem extends Model
{
    protected $table = 'ie_mixtape_items';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $guarded = [];

    /**
     * @return BelongsTo<Mixtape, $this>
     */
    public function mixtape(): BelongsTo
    {
        return $this->belongsTo(Mixtape::class, 'mixtape_id');
    }
}
