<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseKeys;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\DateTime;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\PivotEdge;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows\PlaylistItem;

/**
 * Playlists of members keyed every way, through one table by primary key and another by code.
 */
final class KeysPlaylistResource extends AbstractResource
{
    public static string $type = 'playlists';

    public function fields(): array
    {
        return [
            Id::make()->numeric(),
            Str::make('name')->sortable(),
            MorphToMany::make('items', ['tracks', 'episodes', 'mixes', 'clips'])
                ->through(PlaylistItem::class)
                ->identifiedByRows(owner: 'playlist', type: 'item_type', id: 'item_id', typeMap: ['track' => 'tracks', 'song' => 'tracks', 'episode' => 'episodes', 'mix' => 'mixes', 'clip' => 'clips'])
                ->fillUsing(static fn(mixed $playlist): mixed => $playlist)
                ->fields(
                    Integer::make('position'),
                    DateTime::make('addedAt')->storedAs('added_at')->readOnly(),
                    Str::make('note')->hidden(static fn(mixed $member): bool => \is_object($member) && ($member->title ?? null) === 'Two'),
                    Str::make('caption')->computedUsing(static fn(PivotEdge $edge): string => self::title($edge->parent) . ' > ' . self::title($edge->related) . ' @' . (\is_scalar($edge->pivot['position'] ?? null) ? (string) $edge->pivot['position'] : '?')),
                )
                ->positionedBy('position')
                ->withFilters(Where::make('minPosition', 'pivot.position', '>=')),
            MorphToMany::make('samples', ['samples'])
                ->through(SampleEntry::class)
                ->identifiedByRows(owner: 'owner', type: 'kind', id: 'code', typeMap: ['sample' => 'samples', 'loop' => 'samples'])
                ->fillUsing(static fn(mixed $playlist): mixed => $playlist)
                ->storesAlternateKeys()
                ->fields(Integer::make('gain')),
        ];
    }

    public function filters(): array
    {
        return [Where::make('name')];
    }

    private static function title(mixed $end): string
    {
        $title = \is_object($end) ? $end->title ?? $end->name ?? null : null;

        return \is_string($title) ? $title : '?';
    }
}
