<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Unit\DataProvider\Eloquent;

use haddowg\JsonApi\Exception\SortingUnsupported;
use haddowg\JsonApi\Operation\QueryParameters;
use haddowg\JsonApi\Resource\Sort\SortByField;
use haddowg\JsonApi\Resource\Sort\SortDirective;
use haddowg\JsonApiLaravel\DataProvider\CollectionCriteria;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider;
use haddowg\JsonApiLaravel\Tests\Eloquent\EloquentTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use Workbench\App\Models\Artist;

/**
 * A sort requested of a type that declares none is refused as unsupported, a default sort
 * notwithstanding, as the in-memory provider refuses it.
 *
 * @internal
 */
#[CoversClass(EloquentDataProvider::class)]
final class EloquentSortRefusalTest extends EloquentTestCase
{
    #[Test]
    public function itRejectsSortingWhenNoSortsAreDeclaredUnderADefaultSort(): void
    {
        $this->expectException(SortingUnsupported::class);

        (new EloquentDataProvider(['artists' => Artist::class]))->fetchCollection('artists', new CollectionCriteria(
            new QueryParameters([], [], ['name'], [], []),
            defaultSort: [new SortDirective(SortByField::make('name'), descending: false)],
        ));
    }
}
