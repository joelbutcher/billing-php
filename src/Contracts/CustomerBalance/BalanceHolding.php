<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\CustomerBalance;

use Brick\Money\Currency;
use Brick\Money\Money;
use DomainException;

/**
 * The available credit on account in one currency. Immutable:
 * {@see self::credit()} and {@see self::debit()} return a new holding.
 *
 * A holding is never negative: {@see self::of()} rejects a negative amount and
 * {@see self::debit()} refuses to overdraw. Every operation is single-currency,
 * and mixing currencies throws a `DomainException` rather than returning a
 * {@see BalanceRejection}, because sub-balances are kept per currency and a
 * mismatch means the caller picked the wrong one.
 */
final readonly class BalanceHolding
{
    private function __construct(
        public Money $available,
    ) {}

    public static function zero(Currency $currency): self
    {
        return new self(Money::zero($currency));
    }

    public static function of(Money $available): self
    {
        if ($available->isNegative()) {
            throw new DomainException('A balance holding can never be negative.');
        }

        return new self($available);
    }

    public function credit(Money $amount): self
    {
        $this->assertSameCurrency($amount);

        if (!$amount->isPositive()) {
            throw new DomainException('A credit amount must be strictly positive.');
        }

        return new self($this->available->plus($amount));
    }

    /**
     * Whether a strictly positive amount can be taken without overdrawing the
     * holding. This is the decision behind an
     * {@see BalanceRejectionReason::InsufficientBalance} rejection.
     */
    public function covers(Money $amount): bool
    {
        $this->assertSameCurrency($amount);

        return $amount->isPositive() && !$amount->isGreaterThan($this->available);
    }

    /**
     * Lower the holding by an amount it {@see self::covers()}. Overdrawing throws,
     * so check {@see self::covers()} first when insufficiency is a possible outcome.
     */
    public function debit(Money $amount): self
    {
        if (!$this->covers($amount)) {
            throw new DomainException('A debit cannot overdraw the balance holding.');
        }

        return new self($this->available->minus($amount));
    }

    public function isEmpty(): bool
    {
        return $this->available->isZero();
    }

    private function assertSameCurrency(Money $amount): void
    {
        if ($amount->getCurrency()->getCurrencyCode() !== $this->available->getCurrency()->getCurrencyCode()) {
            throw new DomainException(
                "A holding in {$this->available->getCurrency()->getCurrencyCode()} cannot be combined with "
                . "an amount in {$amount->getCurrency()->getCurrencyCode()}.",
            );
        }
    }
}
