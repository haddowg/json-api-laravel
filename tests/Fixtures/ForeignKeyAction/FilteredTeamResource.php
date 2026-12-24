<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\ForeignKeyAction;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Resource\Filter\Where;
use haddowg\JsonApi\Resource\Filter\WhereHas;

/**
 * Teams filtered by the members read through their `team`.
 */
final class FilteredTeamResource extends AbstractResource
{
    public static string $type = 'fk-teams';

    public function fields(): array
    {
        return [Id::make(), Str::make('name'), HasMany::make('members', 'fk-members', 'team')];
    }

    public function filters(): array
    {
        return [WhereHas::make('staffed', 'members'), Where::make('memberName', 'name')->through('members')];
    }
}
