<?php

declare(strict_types=1);

namespace Workbench\App\MemberMoveRule;

use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\HasOne;

/**
 * Adds `stock`, a `hasMany`, and `pick`, a `hasOne`, which the Eloquent persister writes.
 */
final class EloquentMrShelfResource extends BaseMrShelfResource
{
    public function fields(): array
    {
        return [...parent::fields(), HasMany::make('stock', 'mr-books'), HasOne::make('pick', 'mr-books')->nullable()];
    }
}
