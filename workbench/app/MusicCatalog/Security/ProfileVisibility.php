<?php

declare(strict_types=1);

namespace Workbench\App\MusicCatalog\Security;

use haddowg\JsonApi\Resource\Field\Accessor;

/**
 * The `viewProfile` ability `public-profiles` reads are checked against: a user who sets the
 * `hideProfile` preference is read by no one, directly or through a relation. The ability is
 * a closure taking the row, so the package knows it can't decide a filter without one.
 */
final class ProfileVisibility
{
    public static function visible(object $profile): bool
    {
        $preferences = Accessor::get($profile, 'preferences');

        return !\is_array($preferences) || ($preferences['hideProfile'] ?? false) !== true;
    }
}
