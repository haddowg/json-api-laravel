<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Atomic;

use haddowg\JsonApiLaravel\DataPersister\DataPersisterInterface;
use haddowg\JsonApiLaravel\DataPersister\TransactionalDataPersisterInterface;

/**
 * Whether a type may take part in an Atomic Operations batch. The executor's pre-flight
 * refuses a batch on it, and the OpenAPI metadata leaves the types it refuses out of the
 * batch's schemas, so the two can never disagree.
 *
 * @internal
 */
final class AtomicParticipation
{
    /**
     * The refusal a batch naming `$type` meets, or `null` when the type may join it: its
     * persister must be transactional, and its resource must not declare
     * `#[AsJsonApiResource(atomic: false)]`.
     */
    public static function refusal(string $type, ?DataPersisterInterface $persister, bool $optedOut): ?AtomicOperationsNotSupported
    {
        if ($optedOut) {
            return AtomicOperationsNotSupported::optedOut($type);
        }

        return $persister instanceof TransactionalDataPersisterInterface ? null : new AtomicOperationsNotSupported($type);
    }
}
