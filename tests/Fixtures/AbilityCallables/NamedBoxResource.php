<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AbilityCallables;

use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;

#[AsJsonApiResource(readOnly: true)]
final class NamedBoxResource extends GadgetBoxResource
{
    public static string $type = 'named-boxes';

    protected function gadgetType(): string
    {
        return 'named-gadgets';
    }
}
