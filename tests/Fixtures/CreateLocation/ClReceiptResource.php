<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\CreateLocation;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;
use haddowg\JsonApiLaravel\Operation\Operation;

/**
 * A type that can only be created, so nothing serves `/clReceipts/{id}`.
 */
#[AsJsonApiResource(operations: [Operation::Create])]
final class ClReceiptResource extends AbstractResource
{
    public static string $type = 'clReceipts';

    public function fields(): array
    {
        return [Id::make(), Str::make('body')];
    }
}
