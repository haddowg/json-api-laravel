<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\ComputedRelations;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An import read as a ledger, whose `lines` load with it, so a lazy relation over `lines`
 * renders its data without an include.
 *
 * @property int                                                  $id
 * @property string                                               $title
 * @property \Illuminate\Database\Eloquent\Collection<int, Entry> $lines
 */
final class Ledger extends Model
{
    protected $table = 'cr_imports';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $with = ['lines'];

    /**
     * @var list<string>
     */
    protected $guarded = [];

    /**
     * @return HasMany<Entry, $this>
     */
    public function lines(): HasMany
    {
        return $this->hasMany(Entry::class, 'import_id');
    }
}
