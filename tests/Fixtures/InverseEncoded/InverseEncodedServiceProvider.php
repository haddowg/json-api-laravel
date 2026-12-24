<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\InverseEncoded;

use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider;
use haddowg\JsonApiLaravel\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use Illuminate\Support\ServiceProvider;

/**
 * Serves the {@see EncodedCatalog} from Eloquent, or from memory when `inverse_encoded.store` is
 * `memory`, its hidden mixtape and shelf left out.
 */
final class InverseEncodedServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        JsonApi::register([ShelfResource::class, MixtapeResource::class, ClipResource::class, TuneResource::class, ReelResource::class]);

        if (config('inverse_encoded.store') !== 'memory') {
            JsonApi::provider(new EloquentDataProvider(['shelves' => Shelf::class, 'mixtapes' => Mixtape::class, 'clips' => Clip::class, 'tunes' => Tune::class, 'reels' => Reel::class]), priority: -128);

            return;
        }

        $rows = EncodedCatalog::rows();
        $objects = static fn(string $table): array => \array_map(static fn(array $row): \stdClass => (object) $row, $rows[$table]);
        $visible = static fn(string $table): array => \array_filter($objects($table), static fn(\stdClass $row): bool => $row->hidden !== true);
        $clips = $objects('ie_clips');
        $reels = $objects('ie_reels');
        foreach ($reels as $reel) {
            $reel->clips = \array_values(\array_filter($clips, static fn(\stdClass $clip): bool => $clip->reel_id === $reel->id));
        }
        $mixtapes = $visible('ie_mixtapes');
        foreach ($mixtapes as $mixtape) {
            $mixtape->items = \array_map(static fn(array $row): MixtapeItem => (new MixtapeItem())->forceFill($row), \array_values(\array_filter($rows['ie_mixtape_items'], static fn(array $row): bool => $row['mixtape_id'] === $mixtape->id)));
        }
        $shelves = $visible('ie_shelves');
        foreach ($shelves as $shelf) {
            $shelf->items = \array_map(static fn(array $row): ShelfItem => (new ShelfItem())->forceFill($row), \array_values(\array_filter($rows['ie_shelf_items'], static fn(array $row): bool => $row['shelf_id'] === $shelf->id)));
        }

        foreach (['shelves' => ['', $shelves], 'mixtapes' => ['mixtape-', $mixtapes], 'clips' => ['clip-', $clips], 'tunes' => ['', $objects('ie_tunes')], 'reels' => ['', $reels]] as $type => [$prefix, $records]) {
            $identify = static fn(object $row): string => $prefix . (\is_scalar($row->id ?? null) ? (string) $row->id : '');
            JsonApi::provider(new InMemoryDataProvider($type, \array_combine(\array_map($identify, $records), $records), identify: $identify));
        }
    }
}
