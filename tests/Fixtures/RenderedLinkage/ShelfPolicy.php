<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\RenderedLinkage;

use Workbench\App\Models\User;

/**
 * Anyone, a guest included, may read shelves; only a signed-in user may see their staff books.
 *
 * @internal
 */
final class ShelfPolicy
{
    public function viewAny(?User $user): bool
    {
        return true;
    }

    public function view(?User $user, object $shelf): bool
    {
        return true;
    }

    public function viewStaffBooks(?User $user, object $shelf): bool
    {
        return $user !== null;
    }
}
