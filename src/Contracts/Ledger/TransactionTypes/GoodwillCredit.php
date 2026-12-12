<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;

/**
 * Credit the business granted a customer at its own cost — a service
 * recovery, an apology. Dr `goodwill_credits` / Cr `customer_balance:{residency}`.
 * Distinct from {@see BalanceCredit} because nobody paid for it but the
 * business: it is an expense, not a contra to receivables, and treating it as
 * one would overstate what customers owe. Its tax stays owed: a goodwill
 * gesture does not reduce the supply.
 */
final readonly class GoodwillCredit implements TransactionType
{
    public function wireName(): string
    {
        return 'goodwill_credit';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }

    public function forwardPair(PostingContext $context): AccountPair
    {
        return new AccountPair($context->chart->goodwillCredits(), $context->customerBalance());
    }
}
