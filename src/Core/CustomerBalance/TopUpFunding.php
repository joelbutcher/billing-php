<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance;

use Brick\Money\Money;

/**
 * The cash one gateway charge put on a balance, in one currency, and how much of it the
 * card has already taken back through a chargeback.
 *
 * A withdrawal refunds the card, so it can only return cash that card paid in. This is
 * the ceiling {@see CustomerBalancePolicy::withdrawal()} holds each withdrawal to: the
 * funded amount, less what a dispute claimed, less what the balance has already reserved
 * or paid out against the same charge. Goodwill, refund credits and other balance that
 * never came from the card stay out of it.
 */
final readonly class TopUpFunding
{
    private function __construct(
        public Money $funded,
        public Money $chargedBack,
    ) {}

    public static function of(Money $funded): self
    {
        return new self($funded, Money::zero($funded->getCurrency()));
    }

    /** Another credit from the same charge. */
    public function credited(Money $amount): self
    {
        return new self($this->funded->plus($amount), $this->chargedBack);
    }

    /**
     * A dispute on the charge claimed `$claim` back to the card: all of it, whether the
     * balance covered it or still owes part of it.
     */
    public function afterChargeback(Money $claim): self
    {
        return new self($this->funded, $this->chargedBack->plus($claim));
    }

    /** The dispute was won and the claim came back. */
    public function afterRestoration(Money $claim): self
    {
        return new self($this->funded, $this->chargedBack->minus($claim));
    }

    /**
     * What can still be withdrawn against the charge, given what the balance has already
     * reserved or paid out against it. Never negative.
     */
    public function withdrawable(Money $alreadyWithdrawn): Money
    {
        $left = $this->funded->minus($this->chargedBack)->minus($alreadyWithdrawn);

        return $left->isNegative() ? Money::zero($left->getCurrency()) : $left;
    }
}
