<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\FetchOneSelfLink;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\SingletonContext;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;

/**
 * A singleton serving its fetch and its update.
 */
#[AsJsonApiResource]
final class FoProfileResource extends AbstractResource
{
    public static string $type = 'foProfiles';

    public static string $uriType = 'fo-profile';

    public static bool $singleton = true;

    public function fields(): array
    {
        return [Id::make(), Str::make('body')];
    }

    public function resolveSingletonId(SingletonContext $context): string
    {
        return '1';
    }
}
