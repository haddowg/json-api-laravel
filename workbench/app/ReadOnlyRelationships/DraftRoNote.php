<?php

declare(strict_types=1);

namespace Workbench\App\ReadOnlyRelationships;

use haddowg\JsonApi\OpenApi\Metadata\MetaResult;
use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Response\MetaResponse;
use haddowg\JsonApiLaravel\Action\ActionContext;
use haddowg\JsonApiLaravel\Action\ActionHandlerInterface;
use haddowg\JsonApiLaravel\Action\ActionInput;
use haddowg\JsonApiLaravel\Action\ActionInputFactoryInterface;
use haddowg\JsonApiLaravel\Action\ActionScope;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiAction;

/**
 * Takes a `roNotes` document by `POST` or `PATCH` and answers with its title, storing
 * nothing.
 */
#[AsJsonApiAction(
    type: 'roNotes',
    path: 'draft',
    methods: ['POST', 'PATCH'],
    scope: ActionScope::Collection,
    input: ActionInput::Document,
    inputType: 'roNotes',
    responds: [new MetaResult()],
)]
final class DraftRoNote implements ActionHandlerInterface, ActionInputFactoryInterface
{
    public function newInput(JsonApiRequestInterface $body): object
    {
        return new RoNote();
    }

    public function handle(ActionContext $context): MetaResponse
    {
        $note = $context->input();
        \assert($note instanceof RoNote);

        return $context->meta(['title' => $note->title]);
    }
}
