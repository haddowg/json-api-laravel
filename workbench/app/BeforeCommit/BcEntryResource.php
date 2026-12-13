<?php

declare(strict_types=1);

namespace Workbench\App\BeforeCommit;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\BelongsTo;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;
use haddowg\JsonApiLaravel\Hook\HookContext;
use haddowg\JsonApiLaravel\Hook\NamesParentsToValidateInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * An entry names its ledger, so writing it checks the ledger.
 */
#[AsJsonApiResource]
final class BcEntryResource extends AbstractResource implements NamesParentsToValidateInterface
{
    public static string $type = 'bcEntries';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('kind'),
            BelongsTo::make('ledger', 'bcLedgers'),
        ];
    }

    public function parentsToValidate(object $entity, HookContext $context): iterable
    {
        // A fresh query each time: the before-change snapshot reads its own foreign key.
        $ledger = $entity instanceof \Workbench\App\Models\BcEntry ? $entity->ledger()->first() : ($entity instanceof BcEntry ? $entity->ledger : null);

        return $ledger instanceof Model || $ledger instanceof BcLedger ? [$ledger] : [];
    }
}
