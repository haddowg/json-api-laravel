<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Hook;

/**
 * A resource whose entities affect the validity of other entities, such as an entry whose
 * ledger checks its entries with {@see ValidatesBeforeCommitInterface}.
 *
 * {@see parentsToValidate()} is called for an entity of this type when the request creates,
 * updates or deletes it, or mutates one of its relationships. On an update and a relationship
 * write it is called on the entity as it was before the change and as it is after, so moving
 * an entry from one ledger to another checks both ledgers. On a delete it is called before the
 * entity is deleted. The returned entities are checked before the request commits, once each.
 */
interface NamesParentsToValidateInterface
{
    /**
     * @return iterable<object>
     */
    public function parentsToValidate(object $entity, HookContext $context): iterable;
}
