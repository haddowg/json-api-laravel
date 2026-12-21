<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/**
 * Leaves out the artist and the venue named `Hidden`, so `ak-artists` and `ak-venues` are
 * scoped types.
 *
 * @implements Scope<Model>
 */
final class HidesHiddenArtists implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $builder->where($model->qualifyColumn('name'), '<>', 'Hidden');
    }
}
