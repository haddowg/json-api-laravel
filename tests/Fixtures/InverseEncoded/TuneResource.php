<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseEncoded;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\WhereDoesntHave;
use haddowg\JsonApi\Resource\Filter\WhereHas;

/**
 * A member whose id is its key as it is.
 */
final class TuneResource extends AbstractResource
{
    public static string $type = 'tunes';

    public function fields(): array
    {
        return [Id::make(), Str::make('title'), BelongsToMany::make('mixtapes', 'mixtapes')->inverseOf('items')];
    }

    public function filters(): array
    {
        return [WhereHas::make('mixed', 'mixtapes'), WhereDoesntHave::make('unmixed', 'mixtapes')];
    }
}
