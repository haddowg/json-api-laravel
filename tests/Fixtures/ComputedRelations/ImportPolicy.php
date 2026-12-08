<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\ComputedRelations;

use haddowg\JsonApi\Resource\Field\Accessor;

/**
 * Anyone may read imports, and the `secret` of every import but import 2.
 */
final class ImportPolicy
{
    public function viewAny(?object $user): bool
    {
        return true;
    }

    public function view(?object $user, object $import): bool
    {
        return true;
    }

    public function readSecret(?object $user, object $import): bool
    {
        $id = Accessor::get($import, 'id');

        return !\is_scalar($id) || (string) $id !== '2';
    }
}
