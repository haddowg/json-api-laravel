<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\DataPersister;

/**
 * A persister that keeps the link-row writes it is handed with `$flush = false` in memory
 * until the write's before hooks have run. The rows a write adds, removes or moves change
 * on the parent straight away, so a hook sees the new members, but nothing reaches storage
 * until {@see writeDeferred()}, or the persister's next
 * {@see DataPersisterInterface::create()} or {@see DataPersisterInterface::update()}.
 *
 * The relationship endpoint hands such a persister `$flush = false` and calls
 * {@see writeDeferred()} once the changed parent has passed its checks. A persister that
 * doesn't implement this interface is handed `$flush = true` there, and writes the change
 * as it applies it.
 */
interface DefersRelationshipWritesInterface
{
    /**
     * Writes every link-row change held since the last write, in the passes that keep a
     * unique owner and position key: the deletes, the rows that move at a temporary
     * position, the updates, then the inserts.
     */
    public function writeDeferred(): void;
}
