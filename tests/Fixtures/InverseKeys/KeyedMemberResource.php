<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseKeys;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\IdBuilder;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Filter\WhereDoesntHave;
use haddowg\JsonApi\Resource\Filter\WhereHas;

/**
 * A member type that differs from the others only in how its id is kept.
 */
abstract class KeyedMemberResource extends AbstractResource
{
    abstract protected function id(): IdBuilder;

    protected function forward(): string
    {
        return 'items';
    }

    public function fields(): array
    {
        return [
            $this->id(),
            Str::make('title'),
            BelongsToMany::make('playlists', 'playlists')->inverseOf($this->forward())->countable()->withData(),
        ];
    }

    public function filters(): array
    {
        return [
            WhereHas::make('inPlaylist', 'playlists'),
            WhereDoesntHave::make('unlisted', 'playlists'),
            Where::make('playlistName', 'name')->through('playlists'),
        ];
    }
}
