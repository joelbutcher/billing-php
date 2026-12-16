<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;

/**
 * What a withdrawal asked for: the amount, and the top-up charge the gateway refunds
 * it against. {@see CustomerBalancePolicy::withdrawal()} compares a repeated request
 * with the one already recorded under the same id.
 */
final readonly class WithdrawalRequest
{
    public function __construct(
        public Money $amount,
        public ExternalRef $charge,
    ) {}

    public function isSameAs(self $other): bool
    {
        return (
            $other->amount->getCurrency()->getCurrencyCode() === $this->amount->getCurrency()->getCurrencyCode()
            && $other->amount->isEqualTo($this->amount)
            && $other->charge->equals($this->charge)
        );
    }

    public function describe(): string
    {
        return "{$this->amount} against {$this->charge->provider->value} {$this->charge->type} {$this->charge->id}";
    }
}
