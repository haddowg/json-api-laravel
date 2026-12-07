<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AbilityCallables;

use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;

#[AsJsonApiResource(readOnly: true)]
final class OwnedBoxResource extends GadgetBoxResource
{
    public static string $type = 'owned-boxes';

    protected function gadgetType(): string
    {
        return 'owned-gadgets';
    }
}
