<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\FetchOneSelfLink;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;
use haddowg\JsonApiLaravel\Operation\Operation;

/**
 * A type that can only be created, so nothing serves `/foReceipts/{id}`.
 */
#[AsJsonApiResource(operations: [Operation::Create])]
final class FoReceiptResource extends AbstractResource
{
    public static string $type = 'foReceipts';

    public function fields(): array
    {
        return [Id::make(), Str::make('body'), BelongsTo::make('note', 'foNotes')->nullable()];
    }
}
