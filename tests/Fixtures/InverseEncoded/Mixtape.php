<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseEncoded;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Hidden by a global scope when `hidden` is set.
 */
final class Mixtape extends Model
{
    protected $table = 'ie_mixtapes';

    public $timestamps = false;

    protected static function booted(): void
    {
        self::addGlobalScope('visible', static fn(Builder $query): Builder => $query->where($query->getModel()->qualifyColumn('hidden'), false));
    }
}
