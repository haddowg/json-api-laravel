<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\AbilityCallables;

use haddowg\JsonApiLaravel\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * Each kind of box holds gadget 1 of its kind. Owned gadgets are checked by
 * `[GadgetAbilities::class, 'viewOwn']`, guarded ones by `[GadgetAbilities::class, 'viewAsAdmin']`
 * and named ones by `'GadgetAbilities@viewOwn'`.
 *
 * @internal
 */
final class AbilityCallablesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        JsonApi::register([OwnedBoxResource::class, GuardedBoxResource::class, NamedBoxResource::class, OwnedGadgetResource::class, GuardedGadgetResource::class, NamedGadgetResource::class]);

        $gadget = new GadgetRecord('1', 'g1');
        $box = new GadgetRecord('1', gadget: $gadget);

        $identify = static fn(object $row): string => \property_exists($row, 'id') && \is_string($row->id) ? $row->id : '';
        foreach (['owned', 'guarded', 'named'] as $kind) {
            JsonApi::provider(new InMemoryDataProvider($kind . '-boxes', ['1' => $box], identify: $identify));
            JsonApi::provider(new InMemoryDataProvider($kind . '-gadgets', ['1' => $gadget], identify: $identify));
        }
    }

    public function boot(): void
    {
        Gate::define('viewOwnedGadget', [GadgetAbilities::class, 'viewOwn']);
        Gate::define('viewGuardedGadget', [GadgetAbilities::class, 'viewAsAdmin']);
        Gate::define('viewNamedGadget', GadgetAbilities::class . '@viewOwn');
    }
}
