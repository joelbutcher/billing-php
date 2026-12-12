<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\ReversesSupply;

/**
 * Credit granted because an earlier sale was overstated — a price correction,
 * a returned item billed but never supplied. Dr `credit_notes` / Cr
 * `customer_balance:{residency}`. It reverses income (contra-income) rather
 * than costing the business anything new, which is what separates it from
 * {@see GoodwillCredit}.
 *
 * It {@see ReversesSupply}, so a credit note carrying its per-code tax posts
 * `Dr credit_notes` for the net and `Dr tax_liability:{code}` for each code's
 * tax against the gross to the balance. The credit a netted corrective document
 * raises is built that way, tax and all
 * ({@see \JoelButcher\Billing\Core\CustomerBalance\CreditNoteTransactionFactory}).
 * Without a breakdown it posts the gross against `credit_notes`, which is right
 * only for an untaxed or already-relieved credit.
 */
final readonly class CreditNote implements ReversesSupply
{
    public function wireName(): string
    {
        return 'credit_note';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }

    public function forwardPair(PostingContext $context): AccountPair
    {
        return new AccountPair($context->chart->creditNotes(), $context->customerBalance());
    }
}
