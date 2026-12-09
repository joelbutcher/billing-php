<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

use LogicException;

/**
 * Thrown when a {@see TransactionType} is asked to post against a chart that has
 * no account for it, such as a
 * {@see \JoelButcher\Billing\Contracts\Ledger\TransactionTypes\PrincipalRemittance} on a
 * chart with no principal account; when a stored wire name resolves to no registered type, or when a type is
 * recorded under a wire name that would not replay to it. All are programmer
 * errors — invariant violations — not expected runtime outcomes, so this is an
 * exception rather than a `Result` error.
 */
final class UnsupportedTransactionType extends LogicException
{
    /**
     * A type that moves money owed onward to a principal was posted against a
     * chart that keeps no account for it. Only an {@see AgencyChart} does.
     *
     * @param class-string<ChartOfAccounts> $chart
     */
    public static function needsAPrincipalAccount(string $wireName, string $chart): self
    {
        return new self(
            "Transaction type \"{$wireName}\" moves money owed onward to a principal and needs a chart with a "
            . "principal account; {$chart} has none.",
        );
    }

    /**
     * A type that moves money between the operating account and money held for others
     * was posted against a chart with one kind of bank account. Only a
     * {@see SegregatedAgencyChart} keeps them apart.
     *
     * @param class-string<ChartOfAccounts> $chart
     */
    public static function needsSegregatedBanks(string $wireName, string $chart): self
    {
        return new self(
            "Transaction type \"{$wireName}\" moves money between the operating account and money held for others, and "
            . "needs a chart that keeps them apart; {$chart} does not.",
        );
    }

    /**
     * A stored transaction fact names a type this build does not register. The
     * data is not wrong — wire names are permanent — so the build is: a type was
     * removed, or its wire name changed.
     */
    public static function unknownWireName(string $wireName): self
    {
        return new self("No transaction type is registered under the wire name \"{$wireName}\".");
    }

    /**
     * A stored transaction fact names a type the core has retired. The fact was
     * recorded by an earlier version, and this one can no longer read it: rewrite
     * the stored fact as its upgrade note describes.
     */
    public static function retiredWireName(string $wireName): self
    {
        return new self(
            "The transaction type wire name \"{$wireName}\" is retired. Rewrite the stored fact as the upgrade note "
            . 'for its removal describes.',
        );
    }

    /**
     * A type is about to be recorded under a wire name the registry does not
     * hold. Recording it would succeed and replaying it would not, so the fact
     * would be written into history unreadable.
     *
     * @param class-string<TransactionType> $type
     */
    public static function unregisteredType(string $type, string $wireName): self
    {
        return new self(
            "Transaction type {$type} cannot be recorded: its wire name \"{$wireName}\" is not registered, so the "
            . 'fact could not be replayed.',
        );
    }

    /**
     * A type is about to be recorded under a wire name the registry gives to a
     * different type. Replay would hand back that other type, which may move money
     * the other way, so the stored fact would silently mean something else.
     *
     * @param class-string<TransactionType> $type
     * @param class-string<TransactionType> $claimant
     */
    public static function wireNameClaimedByAnotherType(string $type, string $wireName, string $claimant): self
    {
        return new self(
            "Transaction type {$type} cannot be recorded: its wire name \"{$wireName}\" is registered to "
            . "{$claimant}, so the fact would replay as that type.",
        );
    }
}
