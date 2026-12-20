<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\FetchOneSelfLink;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;
use haddowg\JsonApiLaravel\Operation\Operation;

/**
 * A type that can only be listed, so nothing serves `/foStamps/{id}`.
 */
#[AsJsonApiResource(operations: [Operation::FetchCollection])]
final class FoStampResource extends AbstractResource
{
    public static string $type = 'foStamps';

    public function fields(): array
    {
        return [Id::make(), Str::make('label')];
    }
}
