<?php

declare(strict_types=1);

namespace Workbench\App\BeforeCommit;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;
use haddowg\JsonApiLaravel\Hook\HookContext;
use haddowg\JsonApiLaravel\Hook\ValidatesBeforeCommitInterface;

/**
 * Checked before commit, but written by a persister that can't transact.
 */
#[AsJsonApiResource]
final class BcLooseResource extends AbstractResource implements ValidatesBeforeCommitInterface
{
    public static string $type = 'bcLoose';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('body'),
        ];
    }

    public function validateBeforeCommit(object $entity, HookContext $context): void {}
}
