<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\CustomerBalance;

use Brick\Money\Money;
use DomainException;

/**
 * Guards on movements of internal credit: every credit or application must be
 * strictly positive, and a reversal must be positive and no greater than what was
 * applied.
 *
 * Breaking either rule means the caller has a bug, not that the customer lacks
 * funds, so these throw `DomainException` rather than return a
 * {@see \Superscript\Monads\Result\Result}.
 */
final class BalanceMovement
{
    public static function assertPositiveMovement(Money $amount, string $message): void
    {
        if (!$amount->isPositive()) {
            throw new DomainException($message);
        }
    }

    public static function assertReversible(Money $amount, Money $appliedInCurrency): void
    {
        if (!$amount->isPositive() || $amount->isGreaterThan($appliedInCurrency)) {
            throw new DomainException(
                'A reversal cannot exceed the amount previously applied to the order in that currency.',
            );
        }
    }
}
