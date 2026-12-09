<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

/**
 * Two accounts and the side each one is on, each for the whole transaction
 * amount.
 *
 * Which orientation a pair is in depends on where it came from, and only one
 * source means "the account debited and the account credited":
 *
 * - {@see PostingContext::postingPair()} — the pair as it actually posts. Its
 *   `debit` is debited and its `credit` credited, whichever way the type runs.
 *   Anything that writes or describes ledger lines reads this one.
 * - {@see TransactionType::forwardPair()} — the type's declared pair, in its
 *   forward orientation. For a {@see Direction::Reverse} type (a balance debit, a
 *   chargeback reversal) its `debit` is the account *credited*. Reading its sides
 *   as debited/credited posts those types back to front.
 *
 * Naming the sides keeps a type's direction readable where the type declares it,
 * and {@see reversed()} derives the opposite movement from the pair rather than
 * keeping a second copy of it that could drift.
 *
 * Nothing refuses a pair whose two sides resolve to the same account: a chart is
 * consumer-supplied and may legitimately pool two roles, and the entry still
 * balances.
 */
final readonly class AccountPair
{
    public function __construct(
        public AccountReference $debit,
        public AccountReference $credit,
    ) {}

    /** The same two accounts with the sides swapped — the movement undone. */
    public function reversed(): self
    {
        return new self($this->credit, $this->debit);
    }
}
