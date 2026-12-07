<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\FederatedLeads;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;
use haddowg\JsonApiLaravel\Operation\Operation;

/**
 * @internal
 */
#[AsJsonApiResource(operations: [Operation::FetchCollection, Operation::FetchOne])]
final class LeadResource extends AbstractResource
{
    public static string $type = 'leads';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('name'),
            BelongsTo::make('campaign', 'campaigns')->readOnly(),
            BelongsTo::make('invoice', 'invoices')->readOnly(),
            BelongsTo::make('sourceCampaign', 'campaigns')->readOnly(),
            BelongsTo::make('agent', 'agents')->readOnly(),
        ];
    }

    public function getType(mixed $object): string
    {
        return $object instanceof Lead ? self::$type : '';
    }
}
