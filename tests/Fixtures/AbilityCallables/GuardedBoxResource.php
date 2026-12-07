<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AbilityCallables;

use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;

#[AsJsonApiResource(readOnly: true)]
final class GuardedBoxResource extends GadgetBoxResource
{
    public static string $type = 'guarded-boxes';

    protected function gadgetType(): string
    {
        return 'guarded-gadgets';
    }
}
