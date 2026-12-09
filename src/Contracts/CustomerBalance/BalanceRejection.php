<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\CustomerBalance;

/**
 * Why a balance operation was refused, returned as the error side of a `Result`
 * so the caller has to handle it.
 */
final readonly class BalanceRejection
{
    public function __construct(
        public BalanceRejectionReason $reason,
        public string $message,
    ) {}

    public static function insufficientBalance(): self
    {
        return new self(
            BalanceRejectionReason::InsufficientBalance,
            'The application would exceed the available balance in that currency.',
        );
    }

    public static function exceedsRefundable(): self
    {
        return new self(
            BalanceRejectionReason::ExceedsRefundable,
            'The withdrawal would exceed what can still be refunded on the top-up charge.',
        );
    }

    public static function chargeNotATopUp(): self
    {
        return new self(
            BalanceRejectionReason::ChargeNotATopUp,
            'The withdrawal names a charge that did not top up this balance in that currency.',
        );
    }

    public static function exceedsTopUp(): self
    {
        return new self(
            BalanceRejectionReason::ExceedsTopUp,
            'The withdrawal would exceed what the top-up charge funded on this balance.',
        );
    }

    public static function owedOutstanding(): self
    {
        return new self(
            BalanceRejectionReason::OwedOutstanding,
            'The customer still owes this balance money in that currency; settle it before withdrawing.',
        );
    }

    public static function withdrawalAlreadyFailed(): self
    {
        return new self(
            BalanceRejectionReason::WithdrawalAlreadyFailed,
            'This withdrawal already failed; a retry needs a new withdrawal id.',
        );
    }
}
