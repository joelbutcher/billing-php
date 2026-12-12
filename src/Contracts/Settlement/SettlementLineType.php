<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Settlement;

use Brick\Money\Money;

/**
 * What kind of movement one {@see SettlementLine} records. A real payout file is
 * dominated by rows that are not sales — refunds, chargebacks, dispute fees,
 * reserve holds and releases, adjustments and top-ups — and each of them moves
 * money in a known direction, so the type is what decides whether a line's gross
 * may be positive or negative.
 *
 * This is deliberately NOT {@see \JoelButcher\Billing\Contracts\Shared\ExternalRef::$type},
 * which is provider vocabulary the core never interprets. This is the core's own
 * vocabulary, and the reason it can reason about a report at all.
 *
 * Backing values are stable wire identifiers (they appear in serialized
 * `billing.settlement.report_ingested` and `billing.settlement.line_matched` payloads) — renaming
 * a case must never change its value.
 */
enum SettlementLineType: string
{
    /** A sale the gateway collected and is paying out. */
    case Charge = 'charge';

    /** Money returned to the payer, deducted from the payout. */
    case Refund = 'refund';

    /** Money pulled back by the scheme on a dispute, deducted from the payout. */
    case Chargeback = 'chargeback';

    /** A dispute resolved in the merchant's favour, returning the pulled-back money. */
    case ChargebackReversal = 'chargeback_reversal';

    /** The acquirer's charge for handling a dispute, levied win or lose. */
    case DisputeFee = 'dispute_fee';

    /** Money the gateway withheld into a rolling reserve. */
    case ReserveHold = 'reserve_hold';

    /** Money released back out of a rolling reserve. */
    case ReserveRelease = 'reserve_release';

    /** Money the merchant paid IN to the gateway, typically to clear a negative balance. */
    case MerchantTopUp = 'merchant_top_up';

    /**
     * A correction the gateway applied, in either direction. Which way it runs is
     * precisely what the report is telling us, so it is the one type whose sign
     * the core does not constrain.
     */
    case Adjustment = 'adjustment';

    /**
     * May a line of this type carry {@see $gross}?
     *
     * Zero is refused for every type: a line that moves no money is not a fact
     * about a payout, and admitting it would let a report reconcile on rows that
     * say nothing.
     */
    public function permitsGross(Money $gross): bool
    {
        return match ($this) {
            self::Adjustment => !$gross->isZero(),
            self::Charge, self::ChargebackReversal, self::ReserveRelease, self::MerchantTopUp => $gross->isPositive(),
            self::Refund, self::Chargeback, self::DisputeFee, self::ReserveHold => $gross->isNegative(),
        };
    }
}
