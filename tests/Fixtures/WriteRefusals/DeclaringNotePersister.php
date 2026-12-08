<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\WriteRefusals;

use haddowg\JsonApi\Resource\Field\RelationInterface;
use haddowg\JsonApiLaravel\DataPersister\DeclaresWriteRefusalsInterface;

/**
 * The same persister, declaring one answer for both write refusals.
 *
 * @internal
 */
final class DeclaringNotePersister extends NotePersister implements DeclaresWriteRefusalsInterface
{
    public function __construct(private readonly bool $refuses) {}

    public function canRefuseDetachment(string $type, RelationInterface $relation): bool
    {
        return $this->refuses;
    }

    public function canMissLinkage(string $type, RelationInterface $relation): bool
    {
        return $this->refuses;
    }
}
