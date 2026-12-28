<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\CursorCasts;

/**
 * A value object whose text is not what its column holds.
 */
final readonly class CatalogueNumber implements \Stringable
{
    public function __construct(public string $number) {}

    public function __toString(): string
    {
        return 'no. ' . $this->number;
    }
}
