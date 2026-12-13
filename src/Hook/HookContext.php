<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Hook;

use haddowg\JsonApi\Request\JsonApiRequestInterface;
use haddowg\JsonApi\Resource\Field\Mode;
use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApi\Resource\WrittenMeta;
use haddowg\JsonApiLaravel\DataPersister\BeforeCommitValidation;

/**
 * The immutable context a per-type lifecycle hook
 * ({@see ResourceLifecycleHooksInterface}) receives: the live JSON:API request, the
 * server name the operation dispatched on, the resource type, and — for the
 * relationship-mutation pair — the {@see RelationInterface} being mutated, the
 * parsed linkage, and the {@see Mode} of the mutation.
 *
 * The built-in {@see \haddowg\JsonApiLaravel\EventListener\ResourceHookSubscriber}
 * assembles it from the dispatched event before routing to the resource's hook
 * method, so a resource's hooks read the request/relation context without depending
 * on the package's event classes.
 */
final readonly class HookContext
{
    /**
     * @param object|null $linkage the parsed relationship linkage for a
     *                             relationship-mutation hook (a
     *                             {@see \haddowg\JsonApi\Hydrator\Relationship\ToOneRelationship}
     *                             or {@see \haddowg\JsonApi\Hydrator\Relationship\ToManyRelationship}),
     *                             else null
     */
    public function __construct(
        public JsonApiRequestInterface $request,
        public string $serverName,
        public string $type,
        public ?RelationInterface $relation = null,
        public ?object $linkage = null,
        public ?Mode $mode = null,
        private ?BeforeCommitValidation $beforeCommit = null,
    ) {}

    /**
     * Queues `$entity` to be checked before the write commits, as an entity the write
     * changed is: a {@see \haddowg\JsonApiLaravel\Event\BeforeCommitEvent} is dispatched
     * for it and its resource's {@see ValidatesBeforeCommitInterface::validateBeforeCommit()}
     * runs. Use it from a before hook for an entity the hook changed itself. Inside an Atomic
     * Operations batch the entity joins the batch's checks.
     *
     * @throws \LogicException outside a write, such as from an after hook
     */
    public function validateBeforeCommit(object $entity): void
    {
        if ($this->beforeCommit === null) {
            throw new \LogicException('This hook context was not built for a write, so it cannot queue an entity for validation before commit.');
        }

        $this->beforeCommit->queue($entity, null, $this->serverName, $this->request);
    }

    /**
     * The typed `meta` the write sent: its top-level `meta` and its resource object's
     * `data.meta`, validated against what the type declares. Empty for a write that sent none.
     */
    public function writtenMeta(): WrittenMeta
    {
        return WrittenMeta::of($this->request);
    }
}
