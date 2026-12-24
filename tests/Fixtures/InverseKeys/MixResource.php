<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseKeys;

use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\IdBuilder;
use haddowg\JsonApiLaravel\Eloquent\BinaryUuidEncoder;

final class MixResource extends KeyedMemberResource
{
    public static string $type = 'mixes';

    protected function id(): IdBuilder
    {
        return Id::make()->uuid()->encodeUsing(new BinaryUuidEncoder());
    }
}
