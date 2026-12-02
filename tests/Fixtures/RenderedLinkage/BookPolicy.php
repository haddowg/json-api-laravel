<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\RenderedLinkage;

use Workbench\App\Models\User;

/**
 * Only a read-capable user may list books; anyone may read one.
 *
 * @internal
 */
final class BookPolicy
{
    public function viewAny(?User $user): bool
    {
        return $user?->can_read === true;
    }

    public function view(?User $user, object $book): bool
    {
        return true;
    }
}
