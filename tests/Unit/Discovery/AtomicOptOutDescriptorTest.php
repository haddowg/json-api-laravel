<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Unit\Discovery;

use haddowg\JsonApiLaravel\Discovery\ResourceDescriptor;
use haddowg\JsonApiLaravel\Tests\Fixtures\AtomicRefusal\DraftResource;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A resource's `atomic: false` survives the discovery snapshot, and a snapshot written
 * before the flag existed reads as joining batches.
 *
 * @internal
 */
#[CoversClass(ResourceDescriptor::class)]
final class AtomicOptOutDescriptorTest extends TestCase
{
    public function test_the_opt_out_round_trips_through_the_snapshot(): void
    {
        $descriptor = new ResourceDescriptor(DraftResource::class, 'drafts', 'drafts', ['default'], ['Create'], atomic: false);

        self::assertFalse(ResourceDescriptor::fromArray($descriptor->toArray())->atomic);
    }

    public function test_a_snapshot_without_the_flag_joins_batches(): void
    {
        $legacy = (new ResourceDescriptor(DraftResource::class, 'drafts', 'drafts', ['default'], ['Create']))->toArray();
        unset($legacy['atomic']);

        self::assertTrue(ResourceDescriptor::fromArray($legacy)->atomic);
    }
}
