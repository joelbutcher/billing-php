<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Refunds;

final readonly class RefundRejection
{
    public function __construct(
        public RefundRejectionReason $reason,
        public string $message,
    ) {}

    public static function exceedsRefundable(): self
    {
        return new self(
            RefundRejectionReason::ExceedsRefundable,
            'The refund must be positive and must not take cumulative refunds beyond the captured amount.',
        );
    }

    /**
     * The refund's stated tax does not fit the position of the line it reverses.
     * `$why` names the rule it broke.
     */
    public static function taxExceedsRelievable(string $why): self
    {
        return new self(RefundRejectionReason::TaxExceedsRelievable, $why);
    }
}
