<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\CursorTimes;

/**
 * The date and time columns a track and its cue in a set both hold, one per way Eloquent reads
 * one.
 */
final class HoldsTimes
{
    public const array CASTS = [
        'day' => 'date',
        'day_immutable' => 'immutable_date:Y-m-d',
        'at' => 'datetime',
        'at_immutable' => 'immutable_datetime',
        'at_precise' => 'datetime:Y-m-d H:i:s.u',
        'at_unix' => 'timestamp',
        'clock_cast' => 'datetime:H:i',
        'length' => IntervalCast::class,
    ];

    /**
     * Every column, the uncast ones and Eloquent's own timestamp included.
     */
    public const array COLUMNS = ['day', 'day_immutable', 'at', 'at_immutable', 'at_precise', 'at_unix', 'clock', 'clock_cast', 'length', 'created_at'];

    /**
     * The text each column holds for `$at`.
     *
     * @return array<string, ?string>
     */
    public static function row(?string $at): array
    {
        if ($at === null) {
            return \array_fill_keys(self::COLUMNS, null);
        }
        [$day, $clock] = \explode(' ', $at);

        return [
            'day' => $day,
            'day_immutable' => $day,
            'at' => $at,
            'at_immutable' => $at,
            'at_precise' => $at . '.250000',
            'at_unix' => $at,
            'clock' => $clock,
            'clock_cast' => $clock,
            'length' => \sprintf('P00Y00M%sDT%sH%sM%sS', \substr($day, 8), ...\explode(':', $clock)),
            'created_at' => $at,
        ];
    }
}
