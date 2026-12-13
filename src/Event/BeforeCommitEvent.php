<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Event;

use haddowg\JsonApiLaravel\Hook\HookContext;

/**
 * Dispatched once for each entity the request wrote, named as a parent or queued for
 * validation, after the request's last write and before its transaction commits. A
 * listener that throws a {@see \haddowg\JsonApi\Exception\JsonApiExceptionInterface} fails
 * the request and rolls all of it back; every entity's listeners still run, so the client
 * receives every failure at once. Routed to
 * {@see \haddowg\JsonApiLaravel\Hook\ValidatesBeforeCommitInterface::validateBeforeCommit()}.
 */
final class BeforeCommitEvent
{
    public function __construct(
        public readonly string $type,
        public readonly object $entity,
        public readonly HookContext $context,
    ) {}
}
