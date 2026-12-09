<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;

/**
 * What an order-settlement saga knows about the claim it asked a customer balance to record
 * for what the order had left to fund.
 *
 * Asking is the saga's balance draw: the balance draws what it holds and claims the rest in
 * one write, and what it draws at once arrives as the claim's first settlement. Only
 * settlements ever come off a claim. The claim closes when settlements reach `$amount`, or,
 * once the balance has released it, when they reach what the release says settled it
 * (`$settledAtRelease`). A release is always answered, but a settlement recorded before it
 * can still reach the saga after it, so the release alone does not close the claim. Until
 * then the claim is open and the saga must not complete, because a settlement the balance has
 * recorded may still be on its way, and only this saga allocates it.
 *
 * Money that reaches the order any other way while the claim is open (a card payment, credit
 * applied by hand, a lender's advance) would leave the claim asking for more than the order
 * needs, so the saga marks it `$superseded` and releases it.
 *
 * Each field is persisted with the saga state, so their names and meanings are permanent.
 */
final readonly class ShortfallClaim
{
    /**
     * @param CustomerBalanceId $balance the balance the claim was recorded on
     * @param Money $amount what the order had left to fund when the claim was asked for
     * @param bool $recorded whether `billing.balance.shortfall_recorded` has been seen
     * @param Money $settled what settling applications have brought so far
     * @param bool $released whether `billing.balance.shortfall_released` has been seen
     * @param Money $settledAtRelease what that release says settled the claim; zero until it is seen
     * @param bool $releaseCommanded whether the saga has asked the balance to release it
     * @param bool $superseded whether other money has reached the order since the claim was asked for
     */
    public function __construct(
        public CustomerBalanceId $balance,
        public Money $amount,
        public bool $recorded,
        public Money $settled,
        public bool $released,
        public Money $settledAtRelease,
        public bool $releaseCommanded,
        public bool $superseded,
    ) {}

    /** A claim just asked for: nothing recorded, settled or released yet. */
    public static function asked(CustomerBalanceId $balance, Money $amount): self
    {
        $zero = Money::zero($amount->getCurrency());

        return new self($balance, $amount, false, $zero, false, $zero, false, false);
    }

    public function recorded(): self
    {
        return $this->with(recorded: true);
    }

    public function settledBy(Money $paid): self
    {
        return $this->with(settled: $this->settled->plus($paid));
    }

    /**
     * The balance released the claim, settled by `$settled` in all; no further settlement will
     * be made towards it.
     */
    public function release(Money $settled): self
    {
        return $this->with(released: true, settledAtRelease: $settled);
    }

    public function releasing(): self
    {
        return $this->with(releaseCommanded: true);
    }

    /** Other money reached the order, so the claim no longer measures what it needs. */
    public function supersede(): self
    {
        return $this->with(superseded: true);
    }

    /**
     * True until the balance has recorded the claim and the saga has seen it settled in full,
     * or, once released, seen every settlement the release counted.
     */
    public function isOpen(): bool
    {
        return (
            !$this->recorded || $this->settled->isLessThan($this->released ? $this->settledAtRelease : $this->amount)
        );
    }

    /** True when the claim is recorded and still open, and no release has been asked for. */
    public function awaitsRelease(): bool
    {
        return $this->recorded && !$this->releaseCommanded && $this->isOpen();
    }

    private function with(
        ?bool $recorded = null,
        ?Money $settled = null,
        ?bool $released = null,
        ?Money $settledAtRelease = null,
        ?bool $releaseCommanded = null,
        ?bool $superseded = null,
    ): self {
        return new self(
            $this->balance,
            $this->amount,
            $recorded ?? $this->recorded,
            $settled ?? $this->settled,
            $released ?? $this->released,
            $settledAtRelease ?? $this->settledAtRelease,
            $releaseCommanded ?? $this->releaseCommanded,
            $superseded ?? $this->superseded,
        );
    }
}
