<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\CreateLocation;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;
use haddowg\JsonApiLaravel\Operation\Operation;

/**
 * A type that opts out of its `self` link and still serves its fetch-one.
 */
#[AsJsonApiResource(operations: [Operation::Create, Operation::FetchOne])]
final class ClTokenResource extends AbstractResource
{
    public static string $type = 'clTokens';

    public function emitsSelfLink(): bool
    {
        return false;
    }

    public function fields(): array
    {
        return [Id::make(), Str::make('body')];
    }
}
