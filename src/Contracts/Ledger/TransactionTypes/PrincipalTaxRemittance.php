<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;

/**
 * Tax collected on a principal's behalf and paid over to the principal, because
 * the principal settles that tax with the authority itself. It settles what
 * agency placements credited to the principal's tax account:
 * `Dr principal_tax_creditor:{principal} / Cr bank:{bank}`, the principal being
 * the transaction's counterparty and the bank the one the posting policy's
 * {@see \JoelButcher\Billing\Contracts\Ledger\PayoutBankRouting} chooses.
 *
 * It is the sibling of {@see PrincipalRemittance}, which settles the principal's share.
 * One bank payment that covers both is recorded as one of each with the same
 * payment reference, each under its own external reference; build them with
 * {@see \JoelButcher\Billing\Core\Ledger\RemittanceTransactionFactory}. It posts
 * only against a {@see \JoelButcher\Billing\Contracts\Ledger\AgencyChart}.
 *
 * It is recorded as given: paying more than is owed shows as a debit on the
 * principal's tax account, for reconciliation to find.
 */
final readonly class PrincipalTaxRemittance implements TransactionType
{
    public function wireName(): string
    {
        return 'principal_tax_remittance';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }

    public function forwardPair(PostingContext $context): AccountPair
    {
        return new AccountPair($context->principalTaxCreditor(), $context->payoutBank());
    }
}
