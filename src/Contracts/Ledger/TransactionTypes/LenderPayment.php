<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;

/**
 * The business paying a lender what it owes, out of the business's bank. Dr
 * `lender_clearing:{lender}` / Cr `bank:{ref}`, the bank resolved by the
 * {@see \JoelButcher\Billing\Contracts\Ledger\PayoutBankRouting} the poster supplies.
 *
 * It is the mirror of {@see LenderSettlement}: a refund or clawback leaves
 * `lender_clearing:{lender}` negative, because the business owes the lender more
 * than it owes the business, and this is the payment that clears it. Record one per
 * bank payment, whatever it covers; the core does not match it to the advances inside
 * it. Build it with
 * {@see \JoelButcher\Billing\Core\Ledger\LenderSettlementTransactionFactory::forPayment()}.
 */
final readonly class LenderPayment implements TransactionType
{
    public function wireName(): string
    {
        return 'lender_payment';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }

    public function forwardPair(PostingContext $context): AccountPair
    {
        return new AccountPair($context->lenderClearing(), $context->payoutBank());
    }
}
