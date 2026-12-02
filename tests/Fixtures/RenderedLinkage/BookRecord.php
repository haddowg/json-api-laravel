<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\RenderedLinkage;

/**
 * @internal
 */
final class BookRecord
{
    public function __construct(
        public string $id = '',
        public string $title = '',
    ) {}
}
