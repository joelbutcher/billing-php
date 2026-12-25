<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

use JoelButcher\Ledger\Contracts\AccountReference;

/**
 * An {@see AgencyChart} that keeps money held on different bases in different
 * kinds of bank account: money held for customers, money held as a principal's agent,
 * and the business's own money.
 *
 * Posting places each bank leg with {@see bankOn()}, on the basis
 * {@see basisFor()} resolves for the transaction. The chart carries that routing
 * itself, because it is the only chart that needs one: a segregated chart without a
 * routing cannot be built. Money moves between the
 * business's own account and the others only by a transfer, so the books show
 * every sum that left the money held for others and why.
 */
interface SegregatedAgencyChart extends AgencyChart
{
    /**
     * The basis the transaction's money is held on, which decides the kind of
     * bank account its bank leg lands in.
     *
     * @throws UnroutablePayout when no basis is routed for the transaction (programmer error)
     */
    public function basisFor(Transaction $transaction): HoldingBasis;

    /**
     * The bank account of the kind the basis requires, dimensioned by the bank
     * reference a {@see PayoutBankRouting} chose.
     *
     * @param non-empty-string $ref
     */
    public function bankOn(HoldingBasis $basis, string $ref): AccountReference;
}
