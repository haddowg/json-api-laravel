<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\FetchOneSelfLink;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;

/**
 * The `foBadges` type on the default server, serving every operation.
 */
#[AsJsonApiResource(server: ['default'])]
final class FoBadgeResource extends AbstractResource
{
    public static string $type = 'foBadges';

    public function fields(): array
    {
        return [Id::make(), Str::make('label')];
    }
}
