<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseKeys;

use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\IdBuilder;

final class EpisodeKeyResource extends KeyedMemberResource
{
    public static string $type = 'episodes';

    protected function id(): IdBuilder
    {
        return Id::make()->uuid();
    }
}
