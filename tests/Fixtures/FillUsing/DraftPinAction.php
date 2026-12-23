<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\FillUsing;

use haddowg\JsonApi\Response\DataResponse;
use haddowg\JsonApiLaravel\Action\ActionContext;
use haddowg\JsonApiLaravel\Action\ActionHandlerInterface;
use haddowg\JsonApiLaravel\Action\ActionInput;
use haddowg\JsonApiLaravel\Action\ActionScope;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiAction;

/**
 * Answers with the pin its input document describes, storing nothing.
 */
#[AsJsonApiAction(type: 'pins', path: 'draft', scope: ActionScope::Collection, input: ActionInput::Document, inputType: 'pins')]
final class DraftPinAction implements ActionHandlerInterface
{
    public function handle(ActionContext $context): DataResponse
    {
        $pin = $context->input();
        \assert($pin instanceof Pin);
        $pin->id = 99;

        return $context->data($pin);
    }
}
