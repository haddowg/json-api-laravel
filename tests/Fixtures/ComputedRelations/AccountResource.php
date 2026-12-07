<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\ComputedRelations;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;

/**
 * `squad` is named apart from the `team()` method it reads, so only its closure can load it.
 */
#[AsJsonApiResource(readOnly: true)]
final class AccountResource extends AbstractResource
{
    public static string $type = 'accounts';

    public function fields(): array
    {
        return [
            Id::make()->build(),
            Str::make('name'),
            BelongsTo::make('squad', 'teams')
                ->extractUsing(static fn(Account $account): ?Team => $account->team),
        ];
    }
}
