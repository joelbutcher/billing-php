<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;

/**
 * A processing fee the gateway handed back — typically with a refund, when the
 * scheme or contract returns the fee the original charge cost. Dr
 * `gateway_clearing:{provider}` / Cr `gateway_fees:{provider}` — the {@see Fee}
 * pair, run in reverse: the gateway holds the money again and the fee expense
 * is relieved.
 *
 * A settlement report states it as a negative fee. The amount recorded here is
 * the magnitude, because a transaction amount is strictly positive and the
 * direction belongs to the type; reading the sign into a {@see Fee} instead would
 * post a returned fee as one more fee taken.
 *
 * A refund that attracts a refund *charge* instead is an ordinary {@see Fee}: the
 * gateway kept more money, it did not give any back.
 */
final readonly class FeeReversal implements TransactionType
{
    public function wireName(): string
    {
        return 'fee_reversal';
    }

    public function direction(): Direction
    {
        return Direction::Reverse;
    }

    /** {@see Fee}'s pair, unchanged: {@see direction()} is what runs it the other way. */
    public function forwardPair(PostingContext $context): AccountPair
    {
        return new Fee()->forwardPair($context);
    }
}
