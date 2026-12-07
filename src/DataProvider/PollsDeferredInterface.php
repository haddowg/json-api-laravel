<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\DataProvider;

/**
 * A {@see DefersBatchesInterface} provider that starts a queued read before the level
 * settles, such as a request to another service sent as soon as it is queued. The
 * {@see RelatedIncludeBatcher} calls {@see pollDeferred()} between the steps of an include
 * level, while a step waits on the provider, so that work moves along while the level's other
 * steps run.
 */
interface PollsDeferredInterface extends DefersBatchesInterface
{
    /**
     * Moves the reads this provider has started along without waiting for any of them.
     */
    public function pollDeferred(): void;
}
