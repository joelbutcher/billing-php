<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\RetiredTransactionTypes;

/**
 * The retired wire name `clawback`. Read only, never recorded; see {@see RetiredTransactionType}.
 */
final readonly class Clawback extends RetiredTransactionType
{
    public function wireName(): string
    {
        return 'clawback';
    }
}
