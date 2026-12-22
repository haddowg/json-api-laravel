<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AlternateKey;

use haddowg\JsonApi\Resource\Field\StoredIdForms;

/**
 * Four artists, one of them hidden and one whose identifier is stored in capitals, whose
 * identifiers sort in another order than their primary keys; six albums over them; two
 * labels; two venues, one hidden, whose wire ids encode their codes; plays and pins of
 * each; reviews of two artists; and two playlists.
 *
 * Each row carries its primary key, which the in-memory stores replace with the rendered
 * id, so a pair or foreign key holding a primary key holds that there.
 */
final class AkFixtures
{
    public const string ADA = '0190a000-0000-7000-8000-00000000000a';

    public const string BIX = '1190a000-0000-7000-8000-00000000000b';

    public const string HIDDEN = '0290a000-0000-7000-8000-0000000000ff';

    public const string CY = '0090a000-0000-7000-8000-00000000000c';

    public static function album(int $number): string
    {
        return \sprintf('0190b000-0000-7000-8000-%012d', $number);
    }

    /**
     * Each artist as `[primary key, identifier as stored, name]`.
     *
     * @return list<array{int, string, string}>
     */
    public static function artists(): array
    {
        return [[1, self::ADA, 'Ada'], [2, \strtoupper(self::BIX), 'Bix'], [3, self::HIDDEN, 'Hidden'], [4, self::CY, 'Cy']];
    }

    /**
     * Each album as `[primary key, identifier, title, artist key, label key]`.
     *
     * @return list<array{int, string, string, ?int, ?string}>
     */
    public static function albums(): array
    {
        $albums = [];
        foreach ([[1, 'l1'], [2, 'l1'], [3, null], [4, 'l2'], [1, 'l2'], [2, null]] as $index => [$artist, $label]) {
            $albums[] = [$index + 1, self::album($index + 1), 'Album ' . ($index + 1), $artist, $label];
        }

        return $albums;
    }

    /**
     * Each album's featured artists, by album key.
     *
     * @return array<int, list<int>>
     */
    public static function features(): array
    {
        return [1 => [2], 2 => [1, 4], 3 => [1, 3]];
    }

    /**
     * @return list<array{string, string}>
     */
    public static function labels(): array
    {
        return [['l1', 'One'], ['l2', 'Two']];
    }

    /**
     * Each venue as `[primary key, code, name]`.
     *
     * @return list<array{int, string, string}>
     */
    public static function venues(): array
    {
        return [[1, 'hall', 'Hall'], [2, 'cellar', 'Hidden']];
    }

    /**
     * Each play as `[key, subject type, subject's primary key, album key]`.
     *
     * @return list<array{int, ?string, ?string, ?int}>
     */
    public static function plays(): array
    {
        return [
            [1, 'ak-artists', '1', 1],
            [2, 'ak-albums', '2', 2],
            [3, 'ak-labels', 'l1', 3],
            [4, 'ak-artists', '3', 4],
            [5, 'ak-artists', '2', 1],
            [6, null, null, null],
            [7, 'ak-venues', '1', null],
        ];
    }

    /**
     * Each pin as `[key, item type, item's alternate key as stored]`.
     *
     * @return list<array{int, string, string}>
     */
    public static function pins(): array
    {
        return [
            [1, 'ak-artists', self::ADA],
            [2, 'ak-albums', self::album(2)],
            [3, 'ak-labels', 'l2'],
            [4, 'ak-artists', self::HIDDEN],
            [5, 'ak-artists', \strtoupper(self::BIX)],
            // The decoded alternate key, as the venue's encoder decodes its wire id.
            [6, 'ak-venues', 'hall'],
            [7, 'ak-venues', 'cellar'],
        ];
    }

    /**
     * Each playlist as `[key, name, entries as [type, primary key]]`.
     *
     * @return list<array{int, string, list<array{string, string}>}>
     */
    public static function playlists(): array
    {
        return [
            [1, 'Mix', [['ak-artists', '2'], ['ak-albums', '1'], ['ak-artists', '3']]],
            [2, 'Empty', []],
        ];
    }

    /**
     * Each review as `[key, body, artist key]`.
     *
     * @return list<array{int, string, ?int}>
     */
    public static function reviews(): array
    {
        return [[1, 'Great', 1], [2, 'Fine', 1], [3, 'Loud', 2], [4, 'Unsigned', null]];
    }

    /**
     * The rendered id of the `$type` row whose primary key is `$key`, which the in-memory
     * stores key it by.
     */
    public static function wireId(string $type, int|string $key): ?string
    {
        $rows = match ($type) {
            'ak-artists' => self::artists(),
            'ak-albums' => \array_map(static fn(array $album): array => [$album[0], $album[1]], self::albums()),
            'ak-venues' => \array_map(static fn(array $venue): array => [$venue[0], (new AkVenueCodeEncoder())->encode($venue[1])], self::venues()),
            default => null,
        };
        if ($rows === null) {
            return (string) $key;
        }
        foreach ($rows as $row) {
            if ((string) $row[0] === (string) $key) {
                return StoredIdForms::comparable($row[1]);
            }
        }

        return null;
    }
}
