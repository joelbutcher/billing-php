<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\Ledger\Fixtures;

use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\RecordsSupply;
use JoelButcher\Billing\Contracts\Ledger\ReversesSupply;

/**
 * A consumer's own type that claims to both add to and undo a supply, which the
 * registry refuses: the two markers disagree on which side carries the tax.
 */
final readonly class ChargeOrCredit implements RecordsSupply, ReversesSupply
{
    public function wireName(): string
    {
        return 'x_charge_or_credit';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }

    public function forwardPair(PostingContext $context): AccountPair
    {
        return new AccountPair($context->chart->accountsReceivable(), $context->chart->revenue());
    }
}
