<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\CursorTimes;

/**
 * An enum with no backing value, stored by its name.
 */
enum Mood
{
    case Bright;
    case Dark;
}
