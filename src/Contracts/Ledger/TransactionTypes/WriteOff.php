<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;

/**
 * A receivable given up as uncollectable — where a dunning sequence actually
 * terminates when nothing works. Dr `bad_debt` / Cr `accounts_receivable`:
 * the revenue stays recognised, because the sale really happened, and the
 * loss lands in cost where a bad-debt ratio can be computed from it.
 *
 * It is not a {@see PriceReduction}, which corrects the sale itself and relieves its tax.
 * Its tax stays owed: a bad debt does not reduce the supply.
 */
final readonly class WriteOff implements TransactionType
{
    public function wireName(): string
    {
        return 'write_off';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }

    public function forwardPair(PostingContext $context): AccountPair
    {
        return new AccountPair($context->chart->badDebt(), $context->chart->accountsReceivable());
    }
}
