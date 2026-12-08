<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\ComputedRelations;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;

#[AsJsonApiResource(readOnly: true)]
final class EntryResource extends AbstractResource
{
    public static string $type = 'entries';

    public function fields(): array
    {
        return [
            Id::make()->build(),
            Str::make('label')->sortable(),
        ];
    }

    public function filters(): array
    {
        return [Where::make('label')];
    }
}
