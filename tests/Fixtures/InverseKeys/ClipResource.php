<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseKeys;

use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\IdBuilder;
use haddowg\JsonApiLaravel\Tests\Fixtures\MorphKeys\PrefixCodec;

final class ClipResource extends KeyedMemberResource
{
    public static string $type = 'clips';

    protected function id(): IdBuilder
    {
        return Id::make()->encodeUsing(new PrefixCodec('clip-'));
    }
}
