<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\ComputedRelations;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An account, served as `accounts` and, through a scoping provider, as `auditors`.
 *
 * @property int       $id
 * @property string    $name
 * @property int|null  $team_id
 * @property Team|null $team
 */
final class Account extends Model
{
    protected $table = 'cr_accounts';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $guarded = [];

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }
}
