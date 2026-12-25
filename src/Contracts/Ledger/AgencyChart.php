<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Ledger\Contracts\AccountReference;

/**
 * A chart for a business acting as agent: it collects money on a principal's
 * behalf (e.g. a supplier it resells for), owes the principal's share onward and keeps only its
 * own fee and commission as income.
 *
 * Use it with {@see \JoelButcher\Billing\Core\Ledger\AgencyPostingPolicy}, which
 * splits a placement between {@see principalCreditor()}, {@see feeIncome()} and
 * {@see commissionIncome()}.
 */
interface AgencyChart extends ChartOfAccounts
{
    /**
     * The liability account carrying the amount owed onward to a principal
     * (e.g. a supplier). Credited at placement, by
     * {@see \JoelButcher\Billing\Core\Ledger\AgencyPostingPolicy}, for the
     * principal's share.
     */
    public function principalCreditor(Provider $principal): AccountReference;

    /**
     * The liability account carrying tax collected for a principal that settles
     * that tax with the authority itself. Credited at placement, by
     * {@see \JoelButcher\Billing\Core\Ledger\AgencyPostingPolicy}, for each
     * tax code the placement routes to the principal
     * ({@see TaxSettlement::Principal}), in place of {@see ChartOfAccounts::taxLiability()}.
     *
     * Keep it apart from {@see principalCreditor()}, so the principal's share and
     * the tax it is owed reconcile separately. A `principal_tax_remittance` settles it.
     */
    public function principalTaxCreditor(Provider $principal): AccountReference;

    /**
     * The agent's own fee income, credited at placement for the fee component.
     *
     * It is not the chart's only income account. Commission goes to
     * {@see ChartOfAccounts::commissionIncome()}, and as a full chart this one also
     * answers {@see ChartOfAccounts::revenue()} and
     * {@see ChartOfAccounts::revenueForCategory()}, either of which another posting
     * may credit; an implementation may resolve `revenue()` to this same account.
     * What an agency placement keeps out of income is the principal's share,
     * which it owes onward to {@see principalCreditor()}.
     */
    public function feeIncome(): AccountReference;
}
