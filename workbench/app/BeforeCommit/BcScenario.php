<?php

declare(strict_types=1);

namespace Workbench\App\BeforeCommit;

/**
 * What the before-commit suite's hooks read and record: how to find a ledger and the kinds of
 * its entries on the data layer under test, the ledgers checked, and which ledger a note's
 * before-create hook queues.
 */
final class BcScenario
{
    /** @var (\Closure(object): list<string>)|null the kinds of a ledger's entries */
    public static ?\Closure $kindsOf = null;

    /** @var (\Closure(BcLedger): list<BcEntry>)|null an in-memory ledger's entries */
    public static ?\Closure $entriesOf = null;

    /** @var (\Closure(string): ?object)|null a ledger by id */
    public static ?\Closure $ledger = null;

    /** The id of the ledger a note's before-create hook queues, or null for none. */
    public static ?string $queueOnNoteCreate = null;

    /** @var list<string> the id of each ledger checked, in order */
    public static array $checked = [];

    public static function reset(): void
    {
        self::$queueOnNoteCreate = null;
        self::$checked = [];
    }
}
