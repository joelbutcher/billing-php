<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger;

use Brick\DateTime\Instant;
use JoelButcher\Billing\Contracts\Ledger\ChartOfAccounts;
use JoelButcher\Billing\Contracts\Ledger\JournalEntry;
use JoelButcher\Billing\Contracts\Ledger\JournalSource;
use JoelButcher\Billing\Contracts\Ledger\PlacementPolicy;
use JoelButcher\Billing\Contracts\Ordering\OrderTotals;
use Superscript\Monads\Option\Option;

/**
 * Accrual placement: Dr `accounts_receivable` / Cr `deferred_revenue` (a
 * liability) at placement, instead of recognising revenue immediately. You
 * release `deferred_revenue` to `revenue` on your own recognition schedule
 * (usage-based, time-based); the ledger supplies the accounts, not the schedule.
 *
 * **Tax is not deferred with the revenue.** Output tax is due at the tax point,
 * the supply or invoice date, whether or not the performance obligation has been
 * satisfied, so this policy credits `tax_liability:{code}` at placement exactly
 * as the default policy does. Do not defer the two together.
 */
final readonly class DeferredRevenuePlacementPolicy implements PlacementPolicy
{
    /**
     * @return Option<JournalEntry>
     */
    public function postPlacement(
        JournalSource $source,
        Instant $occurredAt,
        OrderTotals $totals,
        ChartOfAccounts $accounts,
    ): Option {
        return PlacementEntry::of($source, $occurredAt, $totals, $accounts, $accounts->deferredRevenue());
    }
}
