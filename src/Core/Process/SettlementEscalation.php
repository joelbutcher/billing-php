<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Process;

use Brick\DateTime\Instant;
use JoelButcher\Billing\Contracts\Process\EventId;
use JoelButcher\Billing\Contracts\Settlement\SettlementDiscrepancy;
use JoelButcher\Billing\Contracts\Settlement\SettlementId;
use JoelButcher\Billing\Core\Process\Notification\SettlementDiscrepancyEscalated;
use Psl\Iter;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * The pure escalation policy for `billing.settlement.discrepancy_detected`.
 *
 * There is deliberately one operation here and it produces an outbound alert.
 * Catching a disagreement between a gateway report and the ledger is what the
 * Settlement context exists for, so the process may not resolve it, net it off,
 * suppress it or let it age out — it hands it to a human and stops. The absence of
 * any other method is the enforcement.
 *
 * ## Deduplication is by event, never by payload
 *
 * Redelivery must not raise a second alert, so escalation is idempotent. But the key
 * has to be the {@see EventId} from the envelope, not the discrepancy's value.
 * Two genuinely distinct events can carry byte-identical payloads: the same charge
 * reference can go unmatched in two different settlement reports, and a payout
 * mismatch of the same two amounts can recur next week. Comparing values would
 * silently swallow the second one — a real unreconciled discrepancy that no operator
 * ever hears about, which is the exact failure this control exists to prevent.
 * Comparing event ids suppresses only true redelivery of the same fact.
 *
 * `None` therefore means "this event was already raised", never "resolved".
 *
 * @see SettlementDiscrepancyEscalated
 */
final class SettlementEscalation
{
    /**
     * @param EventId $event the envelope identity of the `billing.settlement.discrepancy_detected` message
     * @param EventId ...$alreadyEscalated the events this process has already raised
     *
     * @return Option<SettlementDiscrepancyEscalated>
     */
    public static function escalate(
        SettlementId $settlement,
        EventId $event,
        SettlementDiscrepancy $discrepancy,
        Instant $detectedAt,
        EventId ...$alreadyEscalated,
    ): Option {
        $seen = Iter\any($alreadyEscalated, static fn(EventId $raised): bool => $raised->equals($event));

        if ($seen) {
            return None();
        }

        return Some(new SettlementDiscrepancyEscalated($settlement, $event, $discrepancy, $detectedAt));
    }
}
