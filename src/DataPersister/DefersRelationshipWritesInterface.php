<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\DataPersister;

/**
 * A persister that keeps the relationship writes it is handed with `$flush = false` in memory
 * until the write's before hooks have run. The members a write adds, removes or moves change
 * on the models straight away, so a hook sees them, but nothing reaches storage until
 * {@see writeDeferred()}, or the persister's next {@see DataPersisterInterface::create()} or
 * {@see DataPersisterInterface::update()}.
 *
 * The handler calls {@see writeDeferred()} after the persister's `create()` or `update()`, and
 * on the relationship endpoint once the changed parent has passed its checks, so an override
 * of either that doesn't write the held changes loses nothing. The relationship endpoint hands
 * such a persister `$flush = false`; one that doesn't implement this interface is handed
 * `$flush = true` there, and writes the change as it applies it.
 */
interface DefersRelationshipWritesInterface
{
    /**
     * Holds a write the handler makes through another persister, such as the foreign keys a
     * related type's persister writes, to run with this persister's held writes in order. A
     * store that keeps nothing apart from the models may run it at once.
     *
     * @param \Closure(): void $write
     */
    public function defer(\Closure $write): void;

    /**
     * Runs every write held since the last write, in the order they were made, each keeping
     * the passes that hold a unique owner and position key. With nothing held it does nothing,
     * so calling it again is harmless. A transaction should refuse to commit while writes made
     * inside it are still held.
     */
    public function writeDeferred(): void;
}
