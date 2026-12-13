<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\DataPersister;

/**
 * Runs one write in a transaction on the persister that owns it: the CRUD handler wraps
 * every create, update, delete and relationship mutation in it, and the action invoker
 * every action called with POST, PATCH, PUT or DELETE. A GET action runs through it with no
 * persister, so it opens no transaction.
 *
 * The transaction opens before the write's first step, so a flush a before hook makes
 * joins it, and anything that throws before the commit rolls all of it back. A
 * persister that can't transact runs the write as it is, and inside an Atomic
 * Operations batch the batch owns the transaction, so the write runs in it.
 *
 * Each write also opens an {@see AfterCommit} scope, with or without a transaction: the
 * callbacks registered during the write run once it commits, or once it returns when no
 * transaction opened, and are dropped when it throws. They wait for a transaction the
 * application still holds open.
 *
 * It opens a {@see BeforeCommitValidation} scope the same way. Once the write returns, the
 * outermost scope checks the entities it collected before the transaction commits, and a
 * failed check rolls the write back.
 */
final class WriteTransaction
{
    /**
     * @template T
     *
     * @param \Closure(): T $write
     *
     * @return T
     */
    public static function run(?DataPersisterInterface $persister, ?WriteTransactionContext $context, \Closure $write, ?AfterCommit $afterCommit = null, ?BeforeCommitValidation $beforeCommit = null): mixed
    {
        $inBatch = $context?->isActive() ?? false;
        $transaction = $persister instanceof TransactionalDataPersisterInterface && !$inBatch ? $persister : null;

        $afterCommit?->open();
        $beforeCommit?->open(false, $transaction !== null || $inBatch);
        try {
            $transaction?->beginTransaction();
            try {
                $result = $write();
                $beforeCommit?->validate();
                $transaction?->commit();
            } catch (\Throwable $throwable) {
                $transaction?->rollback();

                throw $throwable;
            }
        } catch (\Throwable $throwable) {
            $beforeCommit?->discard();
            $afterCommit?->discard();

            throw $throwable;
        }

        $beforeCommit?->commit();
        $afterCommit?->commit();

        return $result;
    }
}
