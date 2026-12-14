<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\WriteOrder;

use haddowg\JsonApiLaravel\DataPersister\Eloquent\EloquentDataPersister;
use Illuminate\Database\Eloquent\Model;

/**
 * An Eloquent persister whose `update()` saves the model without calling the one it extends,
 * so it never writes the relationship changes that persister holds.
 */
final class UpdateSkippingPersister extends EloquentDataPersister
{
    public function update(string $type, object $entity): object
    {
        \assert($entity instanceof Model);
        $entity->save();

        return $entity;
    }
}
