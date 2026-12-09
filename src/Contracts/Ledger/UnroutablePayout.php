<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

/**
 * Thrown when {@see PayoutBankRouting} has no account for a payout it is asked
 * to place, or when a bank leg on a {@see SegregatedAgencyChart} cannot be
 * given the {@see HoldingBasis} that decides its kind of account. This is a
 * configuration error — a programmer error — not an expected runtime outcome, so
 * it is an exception rather than a `Result`.
 *
 * It is deliberately not a fallback. Money that lands in the wrong bank account
 * is not recoverable by a later deploy, so the routing refuses rather than
 * guessing.
 */
final class UnroutablePayout extends \LogicException
{
    public static function forCurrency(string $currencyCode): self
    {
        return new self("No payout bank is routed for {$currencyCode}.");
    }

    /**
     * A transfer between the operating account and money held for others was routed
     * to the `Own` basis, which would move the business's own money to itself.
     */
    public static function ownMoneyIsNotHeld(string $wireName): self
    {
        return new self(
            "Transaction type \"{$wireName}\" moves money held for others, but its money is routed to the Own basis.",
        );
    }

    /**
     * A transfer that makes good a gateway fee would be posted on a different basis
     * from the money the fee was taken from, so it would not restore the account the
     * fee left short.
     */
    public static function transferHeldOnAnotherBasis(
        string $feeWireName,
        HoldingBasis $feeBasis,
        string $transferWireName,
        HoldingBasis $transferBasis,
    ): self {
        return new self(
            "A \"{$feeWireName}\" was taken from money held on the {$feeBasis->name} basis, but its "
            . "\"{$transferWireName}\" would be posted on the {$transferBasis->name} basis; route both to the same basis.",
        );
    }

    /** A {@see HoldingBasisRouting} has no basis for the transaction's counterparty. */
    public static function noHoldingBasis(string $provider): self
    {
        return new self("No holding basis is routed for provider \"{$provider}\".");
    }
}
