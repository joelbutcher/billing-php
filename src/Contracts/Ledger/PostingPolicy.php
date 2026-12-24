<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\UnbalancedJournalEntry;

/**
 * A pure function mapping a {@see Transaction} fact to the balanced
 * {@see JournalEntry} that records it. Implementations must be
 * deterministic and side-effect free: the same transaction and chart always
 * yield the same entry.
 *
 * Consumers override posting behaviour by supplying their own policy for a type
 * through {@see \JoelButcher\Billing\Core\Ledger\PostingPolicies}, never by
 * forking the ledger.
 *
 * A policy for a {@see ReversesSupply} or {@see RecordsSupply} type must post the
 * fact's {@see Transaction::$taxes} as well as its amount — net to the income
 * side, each code to `tax_liability:{code}` — or the tax a refund or credit note
 * relieves stays owed in the books, and the tax an additional charge raises is
 * never owed at all. A negative code is tax the fact still owes,
 * so it is *credited* to its liability beside the gross, and each side of the
 * entry then moves the amount plus that owed tax. The ledger records a
 * transaction's entry only when each side moves exactly that, so a policy that
 * posts such a fact as its gross alone is refused there as programmer error.
 */
interface PostingPolicy
{
    /**
     * @throws UnsupportedTransactionType when the policy cannot post the given type (programmer error)
     * @throws UnbalancedJournalEntry when the produced lines do not balance (programmer error)
     */
    public function post(Transaction $transaction, ChartOfAccounts $accounts): JournalEntry;
}
