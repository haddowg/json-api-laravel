<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\CursorTimes;

/**
 * A value object with no text of its own.
 */
final readonly class Tempo
{
    public function __construct(public string $marking) {}
}
