<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\CursorTimes;

/**
 * A value object whose text is what its column holds.
 */
final readonly class Code implements \Stringable
{
    public function __construct(private string $code) {}

    public function __toString(): string
    {
        return $this->code;
    }
}
