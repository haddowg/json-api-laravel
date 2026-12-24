<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Integer;
use haddowg\JsonApi\Resource\Field\MorphToMany;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiLaravel\Tests\Fixtures\IdKinds\IdKinds;
use haddowg\JsonApiLaravel\Tests\Fixtures\IdKinds\IkPin;

/**
 * Books under the key kind `id_kinds.kind` names, whose pins hold each writer's key, or its
 * alternate key when `inverse_rows.alternate` is `stored`.
 */
final class KeyedBookResource extends AbstractResource
{
    public static string $type = 'ikBooks';

    public function fields(): array
    {
        $pins = MorphToMany::make('pins', ['ikWriters'])
            ->through(IkPin::class)
            ->identifiedByRows(owner: 'book', type: 'pin_type', id: 'pin_id')
            ->fields(Integer::make('row')->storedAs('id')->readOnly());

        return [
            IdKinds::id(self::$type),
            Str::make('title')->sortable(),
            config('inverse_rows.alternate') === 'stored' ? $pins->storesAlternateKeys() : $pins,
        ];
    }
}
