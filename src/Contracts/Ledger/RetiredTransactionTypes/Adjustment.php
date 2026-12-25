<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\RetiredTransactionTypes;

/**
 * The retired wire name `adjustment`. Read only, never recorded; see {@see RetiredTransactionType}.
 */
final readonly class Adjustment extends RetiredTransactionType
{
    public function wireName(): string
    {
        return 'adjustment';
    }
}
