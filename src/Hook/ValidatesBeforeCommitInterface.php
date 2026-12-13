<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Hook;

/**
 * A resource that checks an entity once every write of the request has been applied, before
 * the transaction commits.
 *
 * The check runs after the request's last write: after a single create, update or
 * relationship write, or after the last operation of an Atomic Operations batch. It sees the
 * complete state, so a rule such as "a ledger with entries has exactly one default entry"
 * holds once a batch has added all of them. Throwing any
 * {@see \haddowg\JsonApi\Exception\JsonApiExceptionInterface}, such as
 * {@see \haddowg\JsonApiLaravel\Validation\ValidationFailed} or a `409`, rolls back the whole
 * request. Every entity's check runs and the client receives every failure at once.
 *
 * Pointers are relative to the entity's own resource document (`/data/attributes/name`,
 * `/data/relationships/entries`); the package moves them to where the client sent that
 * resource and adds `meta.resource` naming it.
 *
 * The check runs for every entity of this type that the request created, updated or mutated
 * a relationship of, every entity a {@see NamesParentsToValidateInterface} resource names,
 * and every entity queued with {@see HookContext::validateBeforeCommit()} or
 * {@see \haddowg\JsonApiLaravel\Action\ActionContext::validateBeforeCommit()}. An entity the
 * request deleted is never checked, and each entity is checked once.
 *
 * The check validates only. A change it makes to the entity is not saved.
 *
 * The method is sugar over {@see \haddowg\JsonApiLaravel\Event\BeforeCommitEvent}, which a
 * listener can handle for any type.
 */
interface ValidatesBeforeCommitInterface
{
    /**
     * @throws \haddowg\JsonApi\Exception\JsonApiExceptionInterface to fail the request
     */
    public function validateBeforeCommit(object $entity, HookContext $context): void;
}
