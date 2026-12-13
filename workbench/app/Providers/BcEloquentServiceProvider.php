<?php

declare(strict_types=1);

namespace Workbench\App\Providers;

use haddowg\JsonApiLaravel\DataPersister\Eloquent\EloquentDataPersister;
use haddowg\JsonApiLaravel\DataProvider\Eloquent\EloquentDataProvider;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use Illuminate\Support\ServiceProvider;
use Workbench\App\BeforeCommit\BcEntryResource;
use Workbench\App\BeforeCommit\BcLedgerResource;
use Workbench\App\BeforeCommit\BcLooseResource;
use Workbench\App\BeforeCommit\BcNoteResource;
use Workbench\App\BeforeCommit\BcScenario;
use Workbench\App\BeforeCommit\NonTransactionalPersister;
use Workbench\App\BeforeCommit\SpoilBcLedger;
use Workbench\App\Models\BcEntry;
use Workbench\App\Models\BcLedger;
use Workbench\App\Models\BcLoose;
use Workbench\App\Models\BcNote;

/**
 * The before-commit suite on the reference Eloquent provider and persister.
 */
final class BcEloquentServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        JsonApi::register([BcLedgerResource::class, BcEntryResource::class, BcNoteResource::class, BcLooseResource::class, SpoilBcLedger::class]);

        $modelByType = ['bcLedgers' => BcLedger::class, 'bcEntries' => BcEntry::class, 'bcNotes' => BcNote::class, 'bcLoose' => BcLoose::class];
        $persister = new EloquentDataPersister($modelByType);

        JsonApi::provider(new EloquentDataProvider($modelByType), priority: -128);
        JsonApi::persister($persister, priority: -128);
        JsonApi::persister(new NonTransactionalPersister('bcLoose', $persister));

        BcScenario::$ledger = static fn(string $id): ?object => BcLedger::query()->find($id);
        BcScenario::$kindsOf = static function (object $ledger): array {
            \assert($ledger instanceof BcLedger);

            /** @var list<string> */
            return BcEntry::query()->where('bc_ledger_id', $ledger->getKey())->orderBy('id')->pluck('kind')->all();
        };
    }
}
