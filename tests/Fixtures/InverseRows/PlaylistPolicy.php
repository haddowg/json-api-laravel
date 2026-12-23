<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows;

/**
 * Says who may see a playlist's items, by a policy method alone.
 */
final class PlaylistPolicy
{
    public function viewAny(?object $user): bool
    {
        return true;
    }

    public function view(?object $user, object $playlist): bool
    {
        return true;
    }

    public function viewItems(?object $user, object $playlist): bool
    {
        return true;
    }
}
