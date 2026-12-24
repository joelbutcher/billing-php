<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\RetiredTransactionTypes;

/**
 * The retired wire name `finance_settlement`. Read only, never recorded; see {@see RetiredTransactionType}.
 */
final readonly class FinanceSettlement extends RetiredTransactionType
{
    public function wireName(): string
    {
        return 'finance_settlement';
    }
}
