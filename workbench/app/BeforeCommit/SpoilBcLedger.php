<?php

declare(strict_types=1);

namespace Workbench\App\BeforeCommit;

use haddowg\JsonApi\OpenApi\Metadata\NoContent;
use haddowg\JsonApi\Resource\Field\Accessor;
use haddowg\JsonApi\Response\NoContentResponse;
use haddowg\JsonApiLaravel\Action\ActionContext;
use haddowg\JsonApiLaravel\Action\ActionHandlerInterface;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiAction;
use haddowg\JsonApiLaravel\DataPersister\DataPersisterRegistry;

/**
 * A writing action that renames its ledger to "invalid" itself and queues it for validation.
 */
#[AsJsonApiAction(type: 'bcLedgers', path: 'spoil', responds: [new NoContent()])]
final readonly class SpoilBcLedger implements ActionHandlerInterface
{
    public function __construct(private DataPersisterRegistry $persisters) {}

    public function handle(ActionContext $context): NoContentResponse
    {
        $ledger = $context->entity();
        \assert($ledger !== null);

        Accessor::set($ledger, 'name', 'invalid');
        $this->persisters->forType('bcLedgers')->update('bcLedgers', $ledger);
        $context->validateBeforeCommit($ledger);

        return $context->noContent();
    }
}
