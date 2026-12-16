<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\WriteNarrowing;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * A task on Eloquent.
 *
 * @property int $id
 */
final class WnTask extends Model
{
    public $timestamps = false;

    protected $table = 'wn_tasks';

    protected $guarded = [];

    protected $casts = [
        'state' => WnState::class,
        'tags' => 'array',
        'window' => 'array',
        'step' => 'array',
        'contact' => 'array',
    ];

    /**
     * @return BelongsTo<self, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * @return BelongsToMany<self, $this>
     */
    public function watchers(): BelongsToMany
    {
        return $this->belongsToMany(self::class, 'wn_task_watcher', 'task_id', 'watcher_id');
    }
}
