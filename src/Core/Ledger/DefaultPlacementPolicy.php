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
 * Recognises the net as `revenue` the moment the order is placed. That is right
 * for goods delivered at the point of sale, and wrong for anything whose
 * performance obligation stretches past placement; use
 * {@see DeferredRevenuePlacementPolicy} for that.
 *
 * The tax lines are the same under either policy; see {@see PlacementEntry}.
 */
final readonly class DefaultPlacementPolicy implements PlacementPolicy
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
        return PlacementEntry::of($source, $occurredAt, $totals, $accounts, $accounts->revenue());
    }
}
