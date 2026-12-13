<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Financing;

use JoelButcher\Billing\Contracts\Ledger\Transaction;
use Psl\Vec;

/**
 * The ledger-side facts one statement reconciliation is handed.
 *
 * Reconciliation is a pure function: it queries nothing and reads no clock, so the
 * message-aware handler resolves what the ledger knows and passes it in here. No
 * validation happens in this type. Whether each known transaction belongs to the
 * statement's lender, and is of a type a statement can settle, depends on the
 * report, so the reconciliation checks it.
 */
final readonly class LenderStatementFacts
{
    /** @param list<Transaction> $known */
    private function __construct(
        public array $known,
    ) {}

    /**
     * The Transactions the ledger accounts for, against which statement lines are
     * matched. An empty set is legitimate: every line is then unmatched.
     */
    public static function of(Transaction ...$known): self
    {
        return new self(Vec\values($known));
    }
}
