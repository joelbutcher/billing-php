<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

use Brick\Money\Money;

/**
 * Why a reversal of an agency placement was refused, returned as the error
 * side of a `Result` so the caller has to handle it. It names what the reversal
 * asked for and what the placement had left, so the caller can reverse the
 * remainder instead.
 */
final readonly class AgencyReversalRejection
{
    public function __construct(
        public AgencyReversalRejectionReason $reason,
        public Money $requested,
        public Money $remaining,
        public string $message,
    ) {}

    public static function netExceedsRemaining(Money $requested, Money $remaining): self
    {
        return new self(
            AgencyReversalRejectionReason::NetExceedsRemaining,
            $requested,
            $remaining,
            "A reversal of {$requested} net of tax exceeds the {$remaining} left on the placement.",
        );
    }

    /**
     * @param non-empty-string $code
     */
    public static function taxExceedsRemaining(string $code, Money $requested, Money $remaining): self
    {
        return new self(
            AgencyReversalRejectionReason::TaxExceedsRemaining,
            $requested,
            $remaining,
            "A reversal relieves {$requested} of tax code {$code}, but the placement has {$remaining} of it left.",
        );
    }
}
