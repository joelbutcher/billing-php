<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;

/**
 * A lender paying what it owes the business into the business's bank. Dr
 * `bank:{ref}` / Cr `lender_clearing:{lender}`, the bank resolved by the
 * {@see \JoelButcher\Billing\Contracts\Ledger\PayoutBankRouting} the poster supplies.
 *
 * Record one per bank receipt, whatever it covers. A lender usually pays many
 * advances, less its commission clawbacks and refunds, in one transfer, so the
 * core does not match a settlement to the advances inside it: the lender's
 * clearing account nets them. Build it with
 * {@see \JoelButcher\Billing\Core\Ledger\LenderSettlementTransactionFactory}.
 */
final readonly class LenderSettlement implements TransactionType
{
    public function wireName(): string
    {
        return 'lender_settlement';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }

    public function forwardPair(PostingContext $context): AccountPair
    {
        return new AccountPair($context->payoutBank(), $context->lenderClearing());
    }
}
