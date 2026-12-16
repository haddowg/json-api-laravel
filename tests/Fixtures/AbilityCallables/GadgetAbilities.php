<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AbilityCallables;

use Workbench\App\Models\User;

/**
 * Gadget `view` checks registered as class-method Gate abilities. Neither lets a reader in, so
 * a filter refused by one answers `403`.
 */
final class GadgetAbilities
{
    public function viewOwn(User $user, object $gadget): bool
    {
        return \property_exists($gadget, 'owner') && $gadget->owner === $user->getAuthIdentifier();
    }

    public function viewAsAdmin(User $user): bool
    {
        return $user->is_admin;
    }
}
