<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;

/**
 * Money collected on a principal's behalf and paid onward to them. It settles
 * what an agency placement credited to the principal:
 * `Dr principal_creditor:{principal} / Cr bank:{bank}`, the principal being the
 * transaction's counterparty and the bank the one the posting policy's
 * {@see \JoelButcher\Billing\Contracts\Ledger\PayoutBankRouting} chooses.
 *
 * Build one with {@see \JoelButcher\Billing\Core\Ledger\RemittanceTransactionFactory}.
 * It posts only against a {@see \JoelButcher\Billing\Contracts\Ledger\AgencyChart};
 * any other chart has no principal account, and posting refuses.
 *
 * A remittance is recorded as given. Money that has left the bank is a fact, so
 * paying more than is owed is not refused: it shows as a debit on the principal's
 * account, for reconciliation to find.
 */
final readonly class PrincipalRemittance implements TransactionType
{
    public function wireName(): string
    {
        return 'principal_remittance';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }

    public function forwardPair(PostingContext $context): AccountPair
    {
        return new AccountPair($context->principalCreditor(), $context->payoutBank());
    }
}
