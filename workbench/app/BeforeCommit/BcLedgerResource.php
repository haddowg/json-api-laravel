<?php

declare(strict_types=1);

namespace Workbench\App\BeforeCommit;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Accessor;
use haddowg\JsonApi\Resource\Field\HasMany;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApi\Schema\Error\Error;
use haddowg\JsonApi\Schema\Error\ErrorSource;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;
use haddowg\JsonApiLaravel\Hook\HookContext;
use haddowg\JsonApiLaravel\Hook\ValidatesBeforeCommitInterface;
use haddowg\JsonApiLaravel\Validation\ValidationFailed;

/**
 * A ledger is valid when it is not named "invalid" and, once it has entries, exactly one of
 * them is a default entry.
 */
#[AsJsonApiResource]
final class BcLedgerResource extends AbstractResource implements ValidatesBeforeCommitInterface
{
    public static string $type = 'bcLedgers';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('name'),
            HasMany::make('entries', 'bcEntries'),
        ];
    }

    public function validateBeforeCommit(object $entity, HookContext $context): void
    {
        $id = Accessor::get($entity, 'id');
        BcScenario::$checked[] = \is_scalar($id) ? (string) $id : '';

        $errors = [];
        if (Accessor::get($entity, 'name') === 'invalid') {
            $errors[] = self::error('/data/attributes/name', 'The ledger is marked invalid.');
        }

        \assert(BcScenario::$kindsOf !== null);
        $kinds = (BcScenario::$kindsOf)($entity);
        $defaults = \count(\array_filter($kinds, static fn(string $kind): bool => $kind === 'default'));
        if ($kinds !== [] && $defaults !== 1) {
            $errors[] = self::error('/data/relationships/entries', \sprintf('A ledger with entries has exactly one default entry, not %d.', $defaults));
        }

        if ($errors !== []) {
            throw new ValidationFailed($errors);
        }
    }

    private static function error(string $pointer, string $detail): Error
    {
        return new Error(
            status: '422',
            code: 'VALIDATION_FAILED',
            title: 'Unprocessable Entity',
            detail: $detail,
            source: ErrorSource::fromPointer($pointer),
        );
    }
}
