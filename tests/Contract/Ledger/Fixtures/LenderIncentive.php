<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\Ledger\Fixtures;

use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Ledger\Contracts\AccountPair;
use JoelButcher\Ledger\Contracts\Direction;

/**
 * A consumer's own type: part of a lender's advance handed back with the sale
 * standing, booked against revenue. Dr `revenue` / Cr `lender_clearing:{lender}`.
 */
final readonly class LenderIncentive implements TransactionType
{
    public function wireName(): string
    {
        return 'x_lender_incentive';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }

    public function forwardPair(PostingContext $context): AccountPair
    {
        return new AccountPair($context->chart->revenue(), $context->lenderClearing());
    }
}
