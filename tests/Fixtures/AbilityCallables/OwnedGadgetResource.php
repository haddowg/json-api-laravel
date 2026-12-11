<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AbilityCallables;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;
use haddowg\JsonApiLaravel\Operation\Operation;

#[AsJsonApiResource(readOnly: true, abilities: [Operation::FetchOne->value => 'viewOwnedGadget'])]
final class OwnedGadgetResource extends AbstractResource
{
    public static string $type = 'owned-gadgets';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('code'),
        ];
    }
}
