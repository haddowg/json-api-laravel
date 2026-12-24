<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows;

/**
 * Lets nobody list playlists.
 */
final class ClosedPlaylistPolicy
{
    public function viewAny(?object $user): bool
    {
        return false;
    }

    public function view(?object $user, object $playlist): bool
    {
        return true;
    }
}
