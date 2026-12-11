<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AbilityCallables;

/**
 * An in-memory gadget, or a box holding one.
 */
final class GadgetRecord
{
    public function __construct(
        public string $id = '',
        public string $code = '',
        public ?self $gadget = null,
    ) {}
}
