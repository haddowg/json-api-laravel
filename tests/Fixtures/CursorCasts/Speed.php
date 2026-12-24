<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\CursorCasts;

enum Speed: int
{
    case Slow = 33;
    case Fast = 45;
}
