<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\DataProvider;

/**
 * A stored `[type, id]` pair holding a primary key no row holds, whatever the caller may see,
 * so it has no wire id to render. That is a fault in the stored data, raised as a `500`
 * through the unexpected-error path rather than masked. A row the caller's scope hides is
 * not dangling: it is left out as any hidden member is.
 */
final class DanglingStoredPair extends \LogicException
{
    public static function for(?string $parentType, string $relation, string $type, string|int $key): self
    {
        return new self(\sprintf(
            'Relation "%s" of type "%s" stores a pair naming the "%s" primary key "%s", which no row holds, so it has no id to render. Fix or remove the stored pair.',
            $relation,
            $parentType ?? '?',
            $type,
            (string) $key,
        ));
    }
}
