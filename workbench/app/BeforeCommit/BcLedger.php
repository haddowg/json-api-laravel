<?php

declare(strict_types=1);

namespace Workbench\App\BeforeCommit;

/**
 * The in-memory twin of {@see \Workbench\App\Models\BcLedger}. Its `entries` are the entries
 * whose `ledger` is this one, so writing them re-parents the entries, as a foreign key would.
 *
 * @property list<BcEntry> $entries
 */
final class BcLedger
{
    public function __construct(
        public string $id = '',
        public string $name = '',
    ) {}

    public function __isset(string $name): bool
    {
        return $name === 'entries';
    }

    public function __get(string $name): mixed
    {
        \assert($name === 'entries' && BcScenario::$entriesOf !== null);

        return (BcScenario::$entriesOf)($this);
    }

    public function __set(string $name, mixed $value): void
    {
        \assert($name === 'entries' && \is_array($value) && BcScenario::$entriesOf !== null);

        foreach ((BcScenario::$entriesOf)($this) as $entry) {
            if (!\in_array($entry, $value, true)) {
                $entry->ledger = null;
            }
        }
        foreach ($value as $entry) {
            if ($entry instanceof BcEntry) {
                $entry->ledger = $this;
            }
        }
    }
}
