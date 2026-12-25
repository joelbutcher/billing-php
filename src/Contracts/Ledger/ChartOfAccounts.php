<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Ledger\Contracts\AccountReference;

/**
 * The ledger's account plan: which {@see AccountReference} each posting role
 * resolves to.
 *
 * Posting policies and transaction types ask the chart for a role (receivables,
 * a provider's clearing account, a tax code's liability) and never build account
 * codes themselves, so you can rename, split or pool accounts by supplying a
 * different chart without touching any posting logic. The core ships
 * {@see \JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts}, and
 * {@see \JoelButcher\Billing\Core\Ledger\AgencyChartOfAccounts} for a
 * business collecting money on a principal's behalf.
 *
 * Methods taking a provider, residency, code or category return an account
 * dimensioned by it, so the books can answer per-provider or per-rate questions
 * without inference.
 */
interface ChartOfAccounts
{
    public function accountsReceivable(): AccountReference;

    public function gatewayClearing(Provider $provider): AccountReference;

    public function lenderClearing(Provider $lender): AccountReference;

    /**
     * @param non-empty-string $ref
     */
    public function bank(string $ref): AccountReference;

    public function revenue(): AccountReference;

    public function deferredRevenue(): AccountReference;

    /**
     * @param non-empty-string $category
     */
    public function revenueForCategory(string $category): AccountReference;

    public function gatewayFees(Provider $provider): AccountReference;

    /**
     * The cost of disputes raised against the business, dimensioned by the provider
     * that levied it. Deliberately not the same account as {@see gatewayFees()}:
     * dispute cost and processing cost are managed, budgeted and monitored
     * separately, and a ledger that pools them cannot answer what disputes cost.
     */
    public function disputeFees(Provider $provider): AccountReference;

    /**
     * @param non-empty-string $residency the balance-residency dimension (e.g. `internal`, `gateway:acme`)
     */
    public function customerBalance(string $residency): AccountReference;

    /**
     * The liability owed to a tax authority under one tax code, e.g.
     * `tax_liability:TAX_STD`. Output tax is owed from the moment of
     * supply and is never the business's to earn, so it is credited here at
     * placement rather than into revenue.
     *
     * Dimensioned by code because a mixed-rate basket owes different amounts
     * under different rates and a return is filed per rate; a pooled account
     * cannot answer what is owed under which.
     *
     * Credited at placement, or by a transaction of a {@see RecordsSupply} type
     * (an additional charge) that carries its per-code tax. Relieved where the
     * supply is reversed: by a corrective placement that debits it back down, by a
     * whole-entry reversal that flips the original lines, or by a transaction of a
     * {@see ReversesSupply} type — a refund, a refund to balance, a credit note, a
     * price reduction — that carries its per-code tax ({@see Transaction::$taxes}).
     * Such a transaction without a breakdown raises or relieves none of it.
     *
     * @param non-empty-string $code the {@see \JoelButcher\Billing\Contracts\Ordering\TaxLine::$code} the amount was totalled under
     */
    public function taxLiability(string $code): AccountReference;

    /**
     * Receivables given up as uncollectable. An expense rather than contra-income:
     * the sale really happened and the revenue stays recognised — what failed was
     * collection, which is a cost of doing business on credit.
     */
    public function badDebt(): AccountReference;

    /**
     * Receivables the business chose not to collect. An expense, like
     * {@see badDebt()}, but a decision rather than a failure to collect, so it keeps its own account and a
     * bad-debt ratio stays a measure of collection.
     */
    public function waivers(): AccountReference;

    /**
     * Credit granted at the business's own cost, e.g. a service-recovery
     * gesture. An expense, not a contra to income: no sale was overstated, the
     * business simply spent something to keep a customer.
     */
    public function goodwillCredits(): AccountReference;

    /**
     * Credit granted because an earlier sale was overstated. Contra-income,
     * because that is exactly what it says: income previously recognised was
     * too high.
     */
    public function creditNotes(): AccountReference;

    public function refunds(): AccountReference;

    public function chargebacks(): AccountReference;

    public function clawbacks(): AccountReference;

    /**
     * Commission the business earned, dimensioned by the counterparty it was earned from — the
     * lender under the merchant model, the principal under the agency one. Both charts
     * dimension it, because the same journal entry credits a liability to that counterparty and
     * a ledger that pools the income side cannot answer what was earned from whom.
     */
    public function commissionIncome(Provider $counterparty): AccountReference;
}
