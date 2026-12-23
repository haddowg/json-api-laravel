<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsToMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Filter\WhereDoesntHave;
use haddowg\JsonApi\Resource\Filter\WhereHas;
use haddowg\JsonApiLaravel\Tests\Fixtures\IdKinds\IdKinds;

/**
 * Writers under the key kind `id_kinds.kind` names, or whose id is their name, an alternate
 * key, when `inverse_rows.alternate` is set, with the books whose pins point at them.
 */
final class KeyedWriterResource extends AbstractResource
{
    public static string $type = 'ikWriters';

    public function fields(): array
    {
        return [
            config('inverse_rows.alternate') !== null ? Id::make('name') : IdKinds::id(self::$type),
            Str::make('label')->storedAs('name')->sortable(),
            BelongsToMany::make('pinnedIn', 'ikBooks')->inverseOf('pins')->countable(),
        ];
    }

    public function filters(): array
    {
        return [
            WhereHas::make('pinned', 'pinnedIn'),
            WhereDoesntHave::make('unpinned', 'pinnedIn'),
            Where::make('pinnedTitle', 'title')->through('pinnedIn'),
        ];
    }
}
