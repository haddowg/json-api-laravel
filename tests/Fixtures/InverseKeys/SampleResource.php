<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseKeys;

use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\IdBuilder;

final class SampleResource extends KeyedMemberResource
{
    public static string $type = 'samples';

    protected function id(): IdBuilder
    {
        return Id::make('code');
    }

    protected function forward(): string
    {
        return 'samples';
    }
}
