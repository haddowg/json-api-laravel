<?php

declare(strict_types=1);

namespace haddowg\JsonApiLaravel\Tests\Fixtures\ComputedRelations;

use haddowg\JsonApi\Serializer\RelationshipLoadStateInterface;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentRelationshipLoadState;
use haddowg\JsonApiLaravel\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use Illuminate\Support\ServiceProvider;

/**
 * Serves imports, ledgers (imports again), accounts, teams and entries over the store
 * `computed_relations.store` names, `eloquent` or `memory`, and `auditors` (accounts again)
 * through a scoping provider that hides account 4.
 *
 * Seed: imports 1 "Jan" (creator 1, auditor 3, entries a and b), 2 "Feb" (creator 2, auditor 4,
 * entry c), 3 "Mar" (creator 3, auditor 1, no entries) and 4 "Apr" (no creator or auditor, entry
 * d). Accounts 1 Ada and 3 Cleo are on team 1 Core, 2 Brian on team 2 Edge, and 4 Dan on none.
 *
 * @internal
 */
final class ComputedRelationsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        JsonApi::register([ImportResource::class, LedgerResource::class, AccountResource::class, TeamResource::class, EntryResource::class, AuditorResource::class]);
        JsonApi::provider(new HidingAuditorProvider(['4']));

        if (config('computed_relations.store') === 'memory') {
            $core = new TeamRecord('1', 'Core');
            $edge = new TeamRecord('2', 'Edge');
            $ada = new AccountRecord('1', 'Ada', $core);
            $brian = new AccountRecord('2', 'Brian', $edge);
            $cleo = new AccountRecord('3', 'Cleo', $core);
            $dan = new AccountRecord('4', 'Dan');
            $a = new EntryRecord('1', 'a');
            $b = new EntryRecord('2', 'b');
            $c = new EntryRecord('3', 'c');
            $d = new EntryRecord('4', 'd');

            JsonApi::provider(new InMemoryDataProvider('teams', ['1' => $core, '2' => $edge]));
            JsonApi::provider(new InMemoryDataProvider('accounts', ['1' => $ada, '2' => $brian, '3' => $cleo, '4' => $dan]));
            JsonApi::provider(new InMemoryDataProvider('entries', ['1' => $a, '2' => $b, '3' => $c, '4' => $d]));
            $imports = [
                '1' => new ImportRecord('1', 'Jan', $ada, $cleo, [$a, $b]),
                '2' => new ImportRecord('2', 'Feb', $brian, $dan, [$c]),
                '3' => new ImportRecord('3', 'Mar', $cleo, $ada),
                '4' => new ImportRecord('4', 'Apr', null, null, [$d]),
            ];
            JsonApi::provider(new InMemoryDataProvider('imports', $imports));
            JsonApi::provider(new InMemoryDataProvider('ledgers', $imports));

            return;
        }

        JsonApi::provider(new EloquentDataProvider([
            'imports' => Import::class,
            'ledgers' => Ledger::class,
            'accounts' => Account::class,
            'teams' => Team::class,
            'entries' => Entry::class,
        ]), priority: -128);

        $this->app->singleton(RelationshipLoadStateInterface::class, EloquentRelationshipLoadState::class);
    }
}
