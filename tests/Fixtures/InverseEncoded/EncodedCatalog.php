<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseEncoded;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Mixtapes Dawn (1), Dusk (2) and Bulk (4), and Secret (3), which is hidden. Shelf Open holds
 * Dawn by its wire id and Dusk by its key, the hidden Closed holds Bulk, and Far only Secret.
 *
 * - Clip 1 is in Dawn by its key and clip 2 by its wire id. Clip 3 is in Dusk by both, and clip
 *   8 by its wire id under the type's other stored value.
 * - Clips 4 and 5 are only in Secret, one by each form. Clips 6 and 7 are in none.
 * - Clips 101 to 2200 are in Bulk by their wire ids.
 * - Dawn's other rows hold ids that decode to nothing, name no clip, or are null.
 */
final class EncodedCatalog
{
    public const int BULK = 2100;

    /**
     * @return array<string, list<array<string, mixed>>> rows by table
     */
    public static function rows(): array
    {
        $clips = [];
        foreach ([1 => 1, 2 => 2, 3 => 2, 4 => 3, 5 => 3, 6 => 1, 7 => 3, 8 => 4] as $id => $reel) {
            $clips[] = ['id' => $id, 'title' => 'Clip ' . $id, 'reel_id' => $reel];
        }
        $items = [];
        foreach ([
            [1, 'clip', '1'], [1, 'clip', 'clip-2'], [2, 'clip', '3'], [2, 'cut', 'clip-3'], [2, 'cut', 'clip-8'],
            [3, 'clip', 'clip-4'], [3, 'clip', '5'],
            [1, 'clip', 'clip-'], [1, 'clip', 'garbage'], [1, 'clip', ''], [1, 'clip', '7-seven'], [1, 'clip', 'clip-999999'], [1, 'clip', '888888'], [1, 'clip', null],
            [1, 'tune', '1'], [3, 'tune', '2'], [1, 'tune', 'clip-3'],
        ] as [$mixtape, $type, $held]) {
            $items[] = ['mixtape_id' => $mixtape, 'item_type' => $type, 'item_id' => $held];
        }
        for ($id = 101; $id <= 100 + self::BULK; ++$id) {
            $clips[] = ['id' => $id, 'title' => 'Clip ' . $id, 'reel_id' => 5];
            $items[] = ['mixtape_id' => 4, 'item_type' => 'clip', 'item_id' => 'clip-' . $id];
        }

        return [
            'ie_reels' => \array_map(static fn(int $id): array => ['id' => $id, 'name' => 'Reel ' . $id], \range(1, 5)),
            'ie_clips' => $clips,
            'ie_tunes' => \array_map(static fn(int $id): array => ['id' => $id, 'title' => 'Tune ' . $id], [1, 2, 3]),
            'ie_mixtapes' => [['id' => 1, 'name' => 'Dawn', 'hidden' => false], ['id' => 2, 'name' => 'Dusk', 'hidden' => false], ['id' => 3, 'name' => 'Secret', 'hidden' => true], ['id' => 4, 'name' => 'Bulk', 'hidden' => false]],
            'ie_mixtape_items' => \array_map(static fn(int $index, array $row): array => ['id' => $index + 1, ...$row], \array_keys($items), $items),
            'ie_shelves' => [['id' => 1, 'name' => 'Open', 'hidden' => false], ['id' => 2, 'name' => 'Closed', 'hidden' => true], ['id' => 3, 'name' => 'Far', 'hidden' => false]],
            'ie_shelf_items' => [
                ['id' => 1, 'shelf_id' => 1, 'item_type' => 'mixtape', 'item_id' => 'mixtape-1'],
                ['id' => 2, 'shelf_id' => 1, 'item_type' => 'mixtape', 'item_id' => '2'],
                ['id' => 3, 'shelf_id' => 2, 'item_type' => 'mixtape', 'item_id' => 'mixtape-4'],
                ['id' => 4, 'shelf_id' => 3, 'item_type' => 'mixtape', 'item_id' => 'mixtape-3'],
            ],
        ];
    }

    public static function migrate(): void
    {
        self::drop();
        foreach (['ie_reels' => 'name', 'ie_tunes' => 'title', 'ie_clips' => 'title', 'ie_mixtapes' => 'name', 'ie_shelves' => 'name'] as $name => $label) {
            Schema::create($name, static function (Blueprint $table) use ($name, $label): void {
                $table->id();
                $table->string($label);
                if ($name === 'ie_clips') {
                    $table->unsignedBigInteger('reel_id');
                }
                if (\in_array($name, ['ie_mixtapes', 'ie_shelves'], true)) {
                    $table->boolean('hidden');
                }
            });
        }
        foreach (['ie_mixtape_items' => 'mixtape_id', 'ie_shelf_items' => 'shelf_id'] as $name => $owner) {
            Schema::create($name, static function (Blueprint $table) use ($owner): void {
                $table->id();
                $table->unsignedBigInteger($owner)->index();
                $table->string('item_type');
                $table->string('item_id')->nullable();
                $table->index(['item_type', 'item_id']);
            });
        }
        foreach (self::rows() as $table => $rows) {
            foreach (\array_chunk($rows, 500) as $chunk) {
                DB::table($table)->insert($chunk);
            }
        }
    }

    public static function drop(): void
    {
        foreach (['ie_shelf_items', 'ie_mixtape_items', 'ie_shelves', 'ie_mixtapes', 'ie_clips', 'ie_tunes', 'ie_reels'] as $table) {
            Schema::dropIfExists($table);
        }
    }
}
