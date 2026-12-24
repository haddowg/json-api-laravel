<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;

final class ListenerResource extends AbstractResource
{
    public static string $type = 'listeners';

    public function fields(): array
    {
        return [Id::make(), Str::make('name')];
    }
}
