<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\WriteDescription;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;

/**
 * A type with one relation described for readers and writers apart, and one described once.
 *
 * @internal
 */
final class ShelfResource extends AbstractResource
{
    public const string VOLUMES = 'The volumes on the shelf.';

    public const string VOLUMES_ON_WRITE = 'Changing the volumes re-sorts the shelf.';

    public const string FEATURED = 'The volume the shelf shows first.';

    public static string $type = 'shelves';

    public function fields(): array
    {
        return [
            Id::make()->example('s1'),
            Str::make('label')->example('Poetry'),
            HasMany::make('volumes', 'volumes')
                ->describedAs(self::VOLUMES)
                ->describedAsOnWrite(self::VOLUMES_ON_WRITE),
            BelongsTo::make('featured', 'volumes')->nullable()->describedAs(self::FEATURED),
        ];
    }
}
