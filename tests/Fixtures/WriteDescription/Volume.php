<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\WriteDescription;

/**
 * @internal
 */
final class Volume
{
    public function __construct(
        public string $id = '',
        public string $title = '',
    ) {}
}
