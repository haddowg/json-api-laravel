<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseRows;

use haddowg\JsonApi\OpenApi\Metadata\MetaResult;
use haddowg\JsonApi\Response\MetaResponse;
use haddowg\JsonApiLaravel\Action\ActionContext;
use haddowg\JsonApiLaravel\Action\ActionHandlerInterface;
use haddowg\JsonApiLaravel\Action\ActionScope;
use haddowg\JsonApiLaravel\Attribute\AsJsonApiAction;

/**
 * Lists the ids of the tracks its filters keep.
 */
#[AsJsonApiAction(type: 'tracks', path: 'tally', scope: ActionScope::Collection, responds: new MetaResult(), filters: true)]
final class TallyTracksAction implements ActionHandlerInterface
{
    public function handle(ActionContext $context): MetaResponse
    {
        $ids = [];
        foreach ($context->filtered()->each(10) as $track) {
            $ids[] = $context->serializer()->getId($track);
        }

        return $context->meta(['ids' => $ids]);
    }
}
