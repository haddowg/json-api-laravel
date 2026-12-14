<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AtomicRefusal;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;

/**
 * A writable `ledgers` type whose persister is not transactional, so a batch naming it is
 * refused. Its to-one `artist` gives it a relationship operation to refuse too.
 */
#[AsJsonApiResource]
final class LedgerResource extends AbstractResource
{
    public static string $type = 'ledgers';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('name'),
            BelongsTo::make('artist', 'artists'),
        ];
    }
}
