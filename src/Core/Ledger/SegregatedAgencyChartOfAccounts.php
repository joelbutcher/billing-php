<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger;

use JoelButcher\Billing\Contracts\Ledger\HoldingBasis;
use JoelButcher\Billing\Contracts\Ledger\HoldingBasisRouting;
use JoelButcher\Billing\Contracts\Ledger\SegregatedAgencyChart;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Ledger\Contracts\AccountReference;
use JoelButcher\Ledger\Contracts\AccountType;
use JoelButcher\Ledger\Core\AccountCode;

/**
 * The shipped {@see SegregatedAgencyChart}: the accounts of
 * {@see AgencyChartOfAccounts}, with one bank account per holding basis.
 *
 * - {@see HoldingBasis::Customers} resolves to `customer_money_bank:{ref}`;
 * - {@see HoldingBasis::Principal} to `principal_money_bank:{ref}`;
 * - {@see HoldingBasis::Own} to `operating_bank:{ref}`.
 *
 * Give it the {@see HoldingBasisRouting} that says which basis each transaction's
 * money is held on: `new SegregatedAgencyChartOfAccounts(new SingleBasis(HoldingBasis::Customers))`.
 *
 * A plain bank() is the operating account. Posting through
 * {@see \JoelButcher\Billing\Contracts\Ledger\PostingContext} always resolves the
 * basis first, so bank() is only reached by code that names a bank without one.
 */
final readonly class SegregatedAgencyChartOfAccounts implements SegregatedAgencyChart
{
    private AgencyChartOfAccounts $accounts;

    public function __construct(
        private HoldingBasisRouting $bases,
    ) {
        $this->accounts = new AgencyChartOfAccounts();
    }

    public function basisFor(Transaction $transaction): HoldingBasis
    {
        return $this->bases->basisFor($transaction);
    }

    public function bankOn(HoldingBasis $basis, string $ref): AccountReference
    {
        $role = match ($basis) {
            HoldingBasis::Customers => 'customer_money_bank',
            HoldingBasis::Principal => 'principal_money_bank',
            HoldingBasis::Own => 'operating_bank',
        };

        return new AccountReference(AccountType::Asset, AccountCode::dimensioned($role, $ref));
    }

    public function bank(string $ref): AccountReference
    {
        return $this->bankOn(HoldingBasis::Own, $ref);
    }

    public function accountsReceivable(): AccountReference
    {
        return $this->accounts->accountsReceivable();
    }

    public function gatewayClearing(Provider $provider): AccountReference
    {
        return $this->accounts->gatewayClearing($provider);
    }

    public function lenderClearing(Provider $lender): AccountReference
    {
        return $this->accounts->lenderClearing($lender);
    }

    public function revenue(): AccountReference
    {
        return $this->accounts->revenue();
    }

    public function deferredRevenue(): AccountReference
    {
        return $this->accounts->deferredRevenue();
    }

    public function revenueForCategory(string $category): AccountReference
    {
        return $this->accounts->revenueForCategory($category);
    }

    public function gatewayFees(Provider $provider): AccountReference
    {
        return $this->accounts->gatewayFees($provider);
    }

    public function disputeFees(Provider $provider): AccountReference
    {
        return $this->accounts->disputeFees($provider);
    }

    public function customerBalance(string $residency): AccountReference
    {
        return $this->accounts->customerBalance($residency);
    }

    public function taxLiability(string $code): AccountReference
    {
        return $this->accounts->taxLiability($code);
    }

    public function badDebt(): AccountReference
    {
        return $this->accounts->badDebt();
    }

    public function waivers(): AccountReference
    {
        return $this->accounts->waivers();
    }

    public function goodwillCredits(): AccountReference
    {
        return $this->accounts->goodwillCredits();
    }

    public function creditNotes(): AccountReference
    {
        return $this->accounts->creditNotes();
    }

    public function refunds(): AccountReference
    {
        return $this->accounts->refunds();
    }

    public function chargebacks(): AccountReference
    {
        return $this->accounts->chargebacks();
    }

    public function clawbacks(): AccountReference
    {
        return $this->accounts->clawbacks();
    }

    public function commissionIncome(Provider $counterparty): AccountReference
    {
        return $this->accounts->commissionIncome($counterparty);
    }

    public function principalCreditor(Provider $principal): AccountReference
    {
        return $this->accounts->principalCreditor($principal);
    }

    public function principalTaxCreditor(Provider $principal): AccountReference
    {
        return $this->accounts->principalTaxCreditor($principal);
    }

    public function feeIncome(): AccountReference
    {
        return $this->accounts->feeIncome();
    }
}
