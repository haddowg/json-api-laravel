<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\FieldDefaults;

use haddowg\JsonApi\OpenApi\Metadata\MetaResult;
use haddowg\JsonApi\Response\MetaResponse;
use haddowg\JsonApiLaravel\Action\ActionContext;
use haddowg\JsonApiLaravel\Action\ActionHandlerInterface;
use haddowg\JsonApiLaravel\Action\ActionInput;
use haddowg\JsonApiLaravel\Action\ActionScope;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiAction;

/**
 * Answers with what its `broadcasts` input holds, without storing it.
 */
#[AsJsonApiAction(
    type: 'broadcasts',
    path: 'draft',
    methods: ['POST', 'PATCH'],
    scope: ActionScope::Collection,
    input: ActionInput::Document,
    inputType: 'broadcasts',
    responds: [new MetaResult()],
)]
final class DraftBroadcast implements ActionHandlerInterface
{
    public function handle(ActionContext $context): MetaResponse
    {
        $broadcast = $context->input();
        \assert($broadcast instanceof Broadcast);

        return $context->meta([
            'public' => $broadcast->public,
            'opensOn' => $broadcast->opens_on?->format('Y-m-d'),
        ]);
    }
}
