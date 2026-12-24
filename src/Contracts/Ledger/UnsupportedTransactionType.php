<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

use JoelButcher\Ledger\Contracts\UnsupportedTransactionType as LedgerUnsupportedTransactionType;

/**
 * Thrown when a {@see TransactionType} is asked to post against a chart that has
 * no account for it, such as a
 * {@see \JoelButcher\Billing\Contracts\Ledger\TransactionTypes\PrincipalRemittance} on a
 * chart with no principal account, or when a retired type is asked how it posts.
 * Both are programmer errors — invariant violations — not expected runtime
 * outcomes, so this is an exception rather than a `Result` error.
 *
 * The ledger's registry refusals (an unknown or retired wire name, a type that
 * would not replay as itself, a codec that cannot store a fact) are thrown as
 * {@see LedgerUnsupportedTransactionType}, which this extends. Catch that class to
 * cover both.
 */
final class UnsupportedTransactionType extends LedgerUnsupportedTransactionType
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
     * A wire name billing was asked to read or store resolves to a type that
     * implements only the ledger's contract, so it cannot say which accounts it
     * posts to and a billing fact cannot carry it. It was registered directly with
     * the ledger rather than through
     * {@see \JoelButcher\Billing\Core\Ledger\TransactionTypeNames::register()}.
     *
     * @param class-string $type
     */
    public static function notABillingType(string $type, string $wireName): self
    {
        return new self(
            "Transaction type {$type} under the wire name \"{$wireName}\" does not implement "
            . TransactionType::class
            . ', so billing cannot post or store a fact of it.',
        );
    }

    /**
     * A retired type was asked which way it moves money or which accounts it posts
     * to. Billing retired these types before its first public release and did not
     * keep what they posted, so it cannot answer. Recording one is refused anyway;
     * the type exists only so the registry holds its name forever.
     *
     * @param non-empty-string $wireName
     */
    public static function retiredWithoutAPosting(string $wireName): self
    {
        return new self(
            "Transaction type \"{$wireName}\" was retired before the first public release, and how it posted was not "
            . 'kept, so it has no direction or accounts. It can never be recorded.',
        );
    }
}
