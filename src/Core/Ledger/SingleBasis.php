<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger;

use JoelButcher\Billing\Contracts\Ledger\HoldingBasis;
use JoelButcher\Billing\Contracts\Ledger\HoldingBasisRouting;
use JoelButcher\Billing\Contracts\Ledger\Transaction;

/**
 * Every transaction held on one basis: the business holds all the money it
 * collects either for its customers or as one principal's agent. When the
 * basis differs by counterparty, use {@see BasisPerProvider}.
 */
final readonly class SingleBasis implements HoldingBasisRouting
{
    public function __construct(
        public HoldingBasis $basis,
    ) {}

    public function basisFor(Transaction $transaction): HoldingBasis
    {
        return $this->basis;
    }
}
