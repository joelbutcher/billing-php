<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\RecordsSupply;

/**
 * A gateway refund the provider reported as failed after it had succeeded, for example
 * because the card it went to was closed. The money is back with the merchant, so the
 * posted {@see Refund} is taken back out: Dr `gateway_clearing:{provider}` / Cr `refunds`,
 * the refund's pair run in reverse.
 *
 * It {@see RecordsSupply}: the sale the refund undid stands again, so given the per-code
 * tax the refund relieved it credits `refunds` with the net and `tax_liability:{code}`
 * with the tax, raising that tax again.
 */
final readonly class RefundReversal implements RecordsSupply
{
    public function wireName(): string
    {
        return 'refund_reversal';
    }

    public function direction(): Direction
    {
        return Direction::Reverse;
    }

    /** {@see Refund}'s pair, unchanged: {@see direction()} is what runs it the other way. */
    public function forwardPair(PostingContext $context): AccountPair
    {
        return new Refund()->forwardPair($context);
    }
}
