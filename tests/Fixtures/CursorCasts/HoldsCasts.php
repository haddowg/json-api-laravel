<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\CursorCasts;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;

/**
 * The columns a track and its cue in a set both hold, one per kind of cast.
 */
final class HoldsCasts
{
    public const array CASTS = [
        'live' => 'boolean',
        'plays' => 'integer',
        'gain' => 'float',
        'price' => 'decimal:2',
        'speed' => Speed::class,
        'number' => CatalogueNumberCast::class,
        'tags' => 'array',
        'note' => 'encrypted',
        'fee' => PriceCast::class,
        'released' => 'date',
    ];

    public const array COLUMNS = ['live', 'plays', 'gain', 'price', 'speed', 'number', 'tags', 'note', 'title', 'fee', 'released'];

    public static function columns(Blueprint $table): void
    {
        $table->boolean('live')->nullable();
        $table->integer('plays')->nullable();
        $table->float('gain')->nullable();
        $table->decimal('price', 8, 2)->nullable();
        $table->integer('speed')->nullable();
        $table->integer('fee')->nullable();
        $table->date('released')->nullable();
        foreach (['number', 'tags', 'note', 'title'] as $text) {
            $table->text($text)->nullable();
        }
    }

    /**
     * What each column holds for the row ranked `$rank`, equal ranks being ties.
     *
     * @return array<string, mixed>
     */
    public static function row(?int $rank): array
    {
        if ($rank === null) {
            return \array_fill_keys(self::COLUMNS, null);
        }

        return [
            'live' => $rank > 3 ? 1 : 0,
            'plays' => $rank * 7,
            'gain' => $rank / 3,
            'price' => $rank * 1.1,
            'speed' => $rank > 3 ? 45 : 33,
            'number' => 'k' . $rank,
            'tags' => \json_encode(['live', $rank], \JSON_THROW_ON_ERROR),
            'note' => Crypt::encryptString('note ' . $rank),
            'fee' => $rank * 250,
            'released' => \sprintf('2026-03-%02d', $rank),
            'title' => $rank === 1 ? 'untitled' : 'Track ' . $rank,
        ];
    }
}
