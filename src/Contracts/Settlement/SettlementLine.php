<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Settlement;

use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;

/**
 * One line of a gateway settlement report: what kind of movement it is, the
 * gateway resource it settles (referenced by {@see ExternalRef} only — the core
 * never interprets gateway ids), the gross amount that moved and the fee the
 * gateway kept or returned.
 *
 * Gross is signed, and its sign belongs to the {@see SettlementLineType}. A
 * charge credits the merchant and a refund debits them, and both appear on the
 * same payout file; a magnitude with no direction could not tell them apart. Zero
 * is refused for every type — see {@see SettlementLineType::permitsGross()}.
 *
 * The fee is signed too, and unconstrained. A positive fee is money the
 * gateway kept, a negative fee is money it gave back. Both are real: a refund
 * that returns the original processing fee carries a negative fee, and a refund
 * that instead attracts a refund charge carries a positive one. Which happens is
 * scheme, region and contract dependent, so the core records what the report says
 * rather than policing it.
 *
 * The consequence is that a fee may exceed the gross (a fixed fee on a small
 * charge) and {@see net()} may run against the line's own direction. That is
 * fine: it is the report-level reconciliation that must balance, not every
 * individual line.
 */
final readonly class SettlementLine
{
    public function __construct(
        public SettlementLineType $type,
        public ExternalRef $reference,
        public Money $gross,
        public Money $fee,
    ) {
        if (!$type->permitsGross($gross)) {
            throw new InvalidArgumentException("A {$type->value} settlement line gross has the wrong sign.");
        }

        if ($fee->getCurrency()->getCurrencyCode() !== $gross->getCurrency()->getCurrencyCode()) {
            throw new InvalidArgumentException('A settlement line fee must share the gross currency.');
        }
    }

    /** What this line contributes to the payout: gross minus the fee. */
    public function net(): Money
    {
        return $this->gross->minus($this->fee);
    }

    /**
     * Does this line's gross agree with what the ledger recorded for the resource
     * it settles? Reference identity alone is not a match: a line settling 99.99
     * against a 100.00 charge references the right transaction and moves the wrong
     * money, which is the most common reconciliation break there is.
     *
     * Magnitudes are compared. A ledger {@see \JoelButcher\Billing\Contracts\Ledger\Transaction}
     * amount is always positive because the ledger puts direction in the
     * transaction type, not the sign; this line puts it in {@see $type}. Both are
     * ASSUMED to say the same thing about direction, so only the money is
     * compared here — this method does not verify that {@see $type} and the
     * ledger transaction's type agree on direction. A settlement file that
     * reused a charge's own reference on a reversal row (uncommon, but not ruled
     * out by {@see \JoelButcher\Billing\Contracts\Shared\ExternalRef} being
     * provider-opaque) would match here on magnitude alone. Guaranteeing
     * direction agreement is the per-provider translator's responsibility, not
     * this core type's.
     *
     * A differing currency is a disagreement, not a question — it is answered here
     * rather than left to {@see Money::isEqualTo()}, which refuses to compare
     * across currencies at all.
     */
    public function settlesAmount(Money $ledgerAmount): bool
    {
        $gross = $this->gross->abs();

        return $gross->getCurrency()->getCurrencyCode() === $ledgerAmount->getCurrency()->getCurrencyCode()
        && $gross->isEqualTo($ledgerAmount);
    }

    public function equals(self $other): bool
    {
        return (
            $other->type === $this->type
            && $other->reference->equals($this->reference)
            && $other->gross->isEqualTo($this->gross)
            && $other->fee->isEqualTo($this->fee)
        );
    }
}
