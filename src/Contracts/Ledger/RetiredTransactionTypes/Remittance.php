<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger\RetiredTransactionTypes;

/**
 * The retired wire name `remittance`. Read only, never recorded; see {@see RetiredTransactionType}.
 */
final readonly class Remittance extends RetiredTransactionType
{
    public function wireName(): string
    {
        return 'remittance';
    }
}
