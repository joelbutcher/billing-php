<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

/**
 * Decides the {@see HoldingBasis} a transaction's money is held on, so a
 * {@see SegregatedAgencyChart} can place its bank leg in the right kind of
 * account.
 *
 * It is a port, like {@see PayoutBankRouting}, because the basis is not a fact a
 * provider reports: it is a standing arrangement of the business, set by its
 * agreements with its customers and principals. The whole {@see Transaction} is
 * passed so an implementation can route on whatever it carries: the counterparty,
 * the type, the currency.
 */
interface HoldingBasisRouting
{
    /**
     * @throws UnroutablePayout when no basis is configured for this transaction (programmer error)
     */
    public function basisFor(Transaction $transaction): HoldingBasis;
}
