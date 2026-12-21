<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\MatchFilters;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * A record label. A hidden label is out of every query's reach.
 *
 * @property int    $id
 * @property string $name
 * @property bool   $hidden
 */
final class Label extends Model
{
    protected $table = 'mf_labels';

    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $guarded = [];

    protected static function booted(): void
    {
        static::addGlobalScope('visible', static function (Builder $query): void {
            $query->where($query->getModel()->qualifyColumn('hidden'), false);
        });
    }
}
