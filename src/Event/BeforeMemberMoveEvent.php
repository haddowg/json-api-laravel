<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Event;

use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Field\RelationInterface;

/**
 * Dispatched before an add or replace gives a related row a new parent, on a relation where
 * a row has one parent: once per {@see $member} that belongs to another parent
 * ({@see $from}) or to none (`null`). Fired on the relationship endpoints, for
 * relationships set in a create or update body and for each of those in an Atomic
 * Operations batch, when the type's persister reports owners
 * ({@see \haddowg\JsonApiLaravel\DataPersister\ReportsCurrentOwners}) or the relation is
 * written through a foreign key. The policy check on the move has passed by then. A listener
 * that throws aborts the write before the move is stored.
 *
 * {@see $fromType} is the JSON:API type of {@see $from}, which a polymorphic relation can
 * make another type than {@see $type}. It is `null` when no parent holds the member.
 */
final class BeforeMemberMoveEvent
{
    use ReadsWrittenMeta;

    public function __construct(
        public readonly string $type,
        public readonly JsonApiRequestInterface $request,
        public readonly object $parent,
        public readonly RelationInterface $relation,
        public readonly object $member,
        public readonly ?object $from,
        public readonly string $serverName,
        public readonly ?string $fromType = null,
    ) {}
}
