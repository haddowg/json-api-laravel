<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\FetchOneSelfLink;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;
use haddowg\JsonApiLaravel\Operation\Operation;

/**
 * The `foBadges` type on the archive server, where it can only be listed.
 */
#[AsJsonApiResource(server: ['archive'], operations: [Operation::FetchCollection])]
final class FoBadgeArchiveResource extends AbstractResource
{
    public static string $type = 'foBadges';

    public function fields(): array
    {
        return [Id::make(), Str::make('label')];
    }
}
