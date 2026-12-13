<?php

declare(strict_types=1);

namespace Workbench\App\BeforeCommit;

use haddowg\JsonApi\Resource\AbstractResource;
use haddowg\JsonApi\Resource\Field\Id;
use haddowg\JsonApi\Resource\Field\Str;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiResource;
use haddowg\JsonApiLaravel\Hook\HookContext;
use haddowg\JsonApiLaravel\Hook\ResourceLifecycleHooksInterface;
use haddowg\JsonApiLaravel\Hook\ResourceLifecycleHooksTrait;

/**
 * A note's before-create hook queues the ledger the scenario names.
 */
#[AsJsonApiResource]
final class BcNoteResource extends AbstractResource implements ResourceLifecycleHooksInterface
{
    use ResourceLifecycleHooksTrait;

    public static string $type = 'bcNotes';

    public function fields(): array
    {
        return [
            Id::make(),
            Str::make('body'),
        ];
    }

    public function beforeCreate(object $entity, HookContext $context): void
    {
        if (BcScenario::$queueOnNoteCreate === null) {
            return;
        }

        \assert(BcScenario::$ledger !== null);
        $ledger = (BcScenario::$ledger)(BcScenario::$queueOnNoteCreate);
        \assert($ledger !== null);
        $context->validateBeforeCommit($ledger);
    }
}
