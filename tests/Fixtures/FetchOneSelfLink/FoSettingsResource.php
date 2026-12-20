<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\FetchOneSelfLink;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\SingletonContext;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;
use haddowg\JsonApiLaravel\Operation\Operation;

/**
 * A singleton that can only be updated, so nothing serves `GET /fo-settings`.
 */
#[AsJsonApiResource(operations: [Operation::Update])]
final class FoSettingsResource extends AbstractResource
{
    public static string $type = 'foSettings';

    public static string $uriType = 'fo-settings';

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
