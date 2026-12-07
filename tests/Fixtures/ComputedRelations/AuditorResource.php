<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\ComputedRelations;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;

#[AsJsonApiResource(readOnly: true)]
final class AuditorResource extends AbstractResource
{
    public static string $type = 'auditors';

    public function fields(): array
    {
        return [
            Id::make()->build(),
            Str::make('name'),
        ];
    }
}
