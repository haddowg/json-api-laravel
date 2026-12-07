<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\ComputedRelations;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An import, whose JSON:API relations are all computed from these Eloquent relations.
 *
 * @property int         $id
 * @property string      $title
 * @property int|null    $created_by_id
 * @property int|null    $auditor_id
 * @property Account|null $createdBy
 * @property Account|null $auditor
 * @property \Illuminate\Database\Eloquent\Collection<int, Entry> $lines
 */
final class Import extends Model
{
    protected $table = 'cr_imports';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $guarded = [];

    /**
     * @return BelongsTo<Account, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'created_by_id');
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function auditor(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'auditor_id');
    }

    /**
     * @return HasMany<Entry, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(Entry::class, 'import_id');
    }
}
