<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance;

use Brick\Money\Currency;
use Brick\Money\Money;

/**
 * How much of a balance, in one currency, is cash a card paid in and has not yet been
 * spent, withdrawn or taken back.
 *
 * Only this part of a balance can be withdrawn: goodwill, refund credits, credit notes
 * and overpayments are owed to the customer as credit, not as cash. Spending draws on
 * that other credit first and on cash only once it runs out, so a customer keeps as
 * much of their own money withdrawable as their spending allows. A chargeback or a
 * withdrawal takes cash first, because it is cash going back to the card.
 */
final readonly class BalanceCash
{
    private function __construct(
        public Money $held,
    ) {}

    public static function zero(Currency $currency): self
    {
        return new self(Money::zero($currency));
    }

    /** Cash arriving, or coming back. */
    public function plus(Money $amount): self
    {
        return new self($this->held->plus($amount));
    }

    /** Cash leaving, by an amount {@see self::drawnBy()} or {@see self::takenFirst()} worked out. */
    public function minus(Money $amount): self
    {
        return new self($this->held->minus($amount));
    }

    /**
     * How much of a spend of `$amount` comes out of cash, when `$available` was the
     * whole balance before it: whatever the other credit cannot cover.
     */
    public function drawnBy(Money $amount, Money $available): Money
    {
        $fromCash = $amount->minus($available->minus($this->held));

        return self::between($fromCash, $this->held);
    }

    /** How much of `$amount` comes out of cash when cash is taken first. */
    public function takenFirst(Money $amount): Money
    {
        return self::between($amount, $this->held);
    }

    /**
     * How much of a reversal of `$amount` comes back as cash, when the order's
     * applications drew `$drawn` of cash: cash first, never more than was drawn.
     */
    public function returnedBy(Money $amount, Money $drawn): Money
    {
        return $amount->isGreaterThan($drawn) ? $drawn : $amount;
    }

    /**
     * How much of a chargeback recovery of `$recovered` comes out of cash. A top-up's
     * own chargeback is its cash going back to the card, so it takes cash first; any
     * other payment's recovery is spent like a debit, from other credit first.
     */
    public function recoveredBy(Money $recovered, Money $available, bool $ownTopUp): Money
    {
        return $ownTopUp ? $this->takenFirst($recovered) : $this->drawnBy($recovered, $available);
    }

    private static function between(Money $amount, Money $ceiling): Money
    {
        if ($amount->isNegative()) {
            return Money::zero($amount->getCurrency());
        }

        return $amount->isGreaterThan($ceiling) ? $ceiling : $amount;
    }
}
