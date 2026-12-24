<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\Where;

final class PlaylistResource extends AbstractResource
{
    public static string $type = 'playlists';

    public function fields(): array
    {
        return InverseCatalog::$fields[self::$type] ?? [
            Id::make(),
            Str::make('name')->sortable(),
            BelongsTo::make('curator', 'listeners')->nullable(),
            InverseCatalog::$rows ?? InverseCatalog::items(),
        ];
    }

    public function filters(): array
    {
        return [Where::make('name')];
    }
}
