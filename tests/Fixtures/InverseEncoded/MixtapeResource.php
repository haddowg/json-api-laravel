<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseEncoded;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\WhereDoesntHave;
use haddowg\JsonApi\Resource\Filter\WhereHas;
use haddowg\JsonApiLaravel\Tests\Fixtures\MorphKeys\PrefixCodec;

/**
 * An owner of clips that is itself a member of shelves, with an encoded id.
 */
final class MixtapeResource extends AbstractResource
{
    public static string $type = 'mixtapes';

    public function fields(): array
    {
        return [
            Id::make()->encodeUsing(new PrefixCodec('mixtape-')),
            Str::make('name'),
            MorphToMany::make('items', ['clips', 'tunes'])
                ->through(MixtapeItem::class)
                ->identifiedByRows(owner: 'mixtape', type: 'item_type', id: 'item_id', typeMap: ['clip' => 'clips', 'cut' => 'clips', 'tune' => 'tunes'])
                ->fillUsing(static fn(mixed $mixtape): mixed => $mixtape),
            BelongsToMany::make('shelves', 'shelves')->inverseOf('items'),
        ];
    }

    public function filters(): array
    {
        return [WhereHas::make('shelved', 'shelves'), WhereDoesntHave::make('loose', 'shelves')];
    }
}
