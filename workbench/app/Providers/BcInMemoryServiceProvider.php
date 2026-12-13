<?php

declare(strict_types=1);

namespace Workbench\App\Providers;

use haddowg\JsonApi\Resource\Field\Accessor;
use haddowg\JsonApiLaravel\DataPersister\InMemoryDataPersister;
use haddowg\JsonApiLaravel\DataProvider\InMemoryDataProvider;
use haddowg\JsonApiLaravel\DataProvider\InMemorySnapshotCoordinator;
use haddowg\JsonApiLaravel\Facades\JsonApi;
use Illuminate\Support\ServiceProvider;
use Workbench\App\BeforeCommit\BcEntry;
use Workbench\App\BeforeCommit\BcEntryResource;
use Workbench\App\BeforeCommit\BcLedger;
use Workbench\App\BeforeCommit\BcLedgerResource;
use Workbench\App\BeforeCommit\BcLooseResource;
use Workbench\App\BeforeCommit\BcNote;
use Workbench\App\BeforeCommit\BcNoteResource;
use Workbench\App\BeforeCommit\BcScenario;
use Workbench\App\BeforeCommit\NonTransactionalPersister;
use Workbench\App\BeforeCommit\SpoilBcLedger;

/**
 * The before-commit suite on the in-memory witness: ledger 1 holds default entry 1 and
 * normal entry 2, ledger 2 holds default entry 3, and ledger 3 is named "invalid".
 */
final class BcInMemoryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        JsonApi::register([BcLedgerResource::class, BcEntryResource::class, BcNoteResource::class, BcLooseResource::class, SpoilBcLedger::class]);

        /** @var InMemorySnapshotCoordinator $coordinator */
        $coordinator = $this->app->make(InMemorySnapshotCoordinator::class);

        $first = new BcLedger('1', 'first');
        $second = new BcLedger('2', 'second');
        $ledgers = new InMemoryDataProvider('bcLedgers', ['1' => $first, '2' => $second, '3' => new BcLedger('3', 'invalid')], identify: self::identify(), assignId: self::assignId(), coordinator: $coordinator);
        JsonApi::provider($ledgers);

        $entries = new InMemoryDataProvider(
            'bcEntries',
            ['1' => new BcEntry('1', 'default', $first), '2' => new BcEntry('2', 'normal', $first), '3' => new BcEntry('3', 'default', $second)],
            identify: self::identify(),
            assignId: self::assignId(),
            coordinator: $coordinator,
        );
        JsonApi::provider($entries);
        $resolver = static fn(string $type, string $id): ?object => match ($type) {
            'bcLedgers' => $ledgers->store()->find($id),
            'bcEntries' => $entries->store()->find($id),
            default => null,
        };
        JsonApi::persister(new InMemoryDataPersister('bcLedgers', $ledgers->store(), static fn(): BcLedger => new BcLedger(), $resolver));
        JsonApi::persister(new InMemoryDataPersister('bcEntries', $entries->store(), static fn(): BcEntry => new BcEntry(), $resolver));

        $notes = new InMemoryDataProvider('bcNotes', [], identify: self::identify(), assignId: self::assignId(), coordinator: $coordinator);
        JsonApi::provider($notes);
        JsonApi::persister(new InMemoryDataPersister('bcNotes', $notes->store(), static fn(): BcNote => new BcNote()));

        $loose = new InMemoryDataProvider('bcLoose', [], identify: self::identify(), assignId: self::assignId(), coordinator: $coordinator);
        JsonApi::provider($loose);
        JsonApi::persister(new NonTransactionalPersister('bcLoose', new InMemoryDataPersister('bcLoose', $loose->store(), static fn(): BcNote => new BcNote())));

        BcScenario::$ledger = static fn(string $id): ?object => $ledgers->store()->find($id);
        BcScenario::$entriesOf = static function (BcLedger $ledger) use ($entries): array {
            $held = [];
            foreach ($entries->store()->all() as $entry) {
                if ($entry instanceof BcEntry && $entry->ledger !== null && $entry->ledger->id === $ledger->id) {
                    $held[] = $entry;
                }
            }

            return $held;
        };
        BcScenario::$kindsOf = static function (object $ledger): array {
            \assert($ledger instanceof BcLedger && BcScenario::$entriesOf !== null);

            return \array_map(static fn(BcEntry $entry): string => $entry->kind, (BcScenario::$entriesOf)($ledger));
        };
    }

    private static function identify(): \Closure
    {
        return static function (object $item): string {
            $id = Accessor::get($item, 'id');

            return \is_scalar($id) ? (string) $id : '';
        };
    }

    private static function assignId(): \Closure
    {
        return static function (object $item, string $id): void {
            Accessor::set($item, 'id', $id);
        };
    }
}
