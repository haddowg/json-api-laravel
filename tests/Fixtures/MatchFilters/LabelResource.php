<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\MatchFilters;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;

#[AsJsonApiResource(readOnly: true)]
final class LabelResource extends AbstractResource
{
    public static string $type = 'mfLabels';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('name'),
            // The same column under another name, for a comparison reaching a renamed field.
            Str::make('imprint')->storedAs('name'),
        ];
    }
}
