<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger;

use JoelButcher\Billing\Contracts\Ledger\AgencyChart;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Ledger\Contracts\AccountReference;
use JoelButcher\Ledger\Contracts\AccountType;
use JoelButcher\Ledger\Core\AccountCode;

/**
 * The shipped {@see AgencyChart} for a business acting as agent.
 *
 * Its income is its fee: revenue() and feeIncome() resolve to the same
 * `fee_income` account, revenueForCategory() to `fee_income:{category}` and
 * deferredRevenue() to `deferred_fee_income`. bank() resolves to
 * `held_money_bank:{ref}`: the chart says the money is held for others but not
 * on which basis. To keep money held for customers apart from money held as a
 * principal's agent, use {@see SegregatedAgencyChartOfAccounts}.
 * Tax a principal settles itself is owed on `principal_tax_creditor:{principal}`.
 */
final readonly class AgencyChartOfAccounts implements AgencyChart
{
    public function accountsReceivable(): AccountReference
    {
        return new AccountReference(AccountType::Asset, 'accounts_receivable');
    }

    public function gatewayClearing(Provider $provider): AccountReference
    {
        return new AccountReference(AccountType::Asset, AccountCode::dimensioned('gateway_clearing', $provider->value));
    }

    public function lenderClearing(Provider $lender): AccountReference
    {
        return new AccountReference(AccountType::Asset, AccountCode::dimensioned('lender_clearing', $lender->value));
    }

    public function bank(string $ref): AccountReference
    {
        return new AccountReference(AccountType::Asset, AccountCode::dimensioned('held_money_bank', $ref));
    }

    public function revenue(): AccountReference
    {
        return new AccountReference(AccountType::Income, 'fee_income');
    }

    public function deferredRevenue(): AccountReference
    {
        return new AccountReference(AccountType::Liability, 'deferred_fee_income');
    }

    public function revenueForCategory(string $category): AccountReference
    {
        return new AccountReference(AccountType::Income, AccountCode::dimensioned('fee_income', $category));
    }

    public function gatewayFees(Provider $provider): AccountReference
    {
        return new AccountReference(AccountType::Expense, AccountCode::dimensioned('gateway_fees', $provider->value));
    }

    public function disputeFees(Provider $provider): AccountReference
    {
        return new AccountReference(AccountType::Expense, AccountCode::dimensioned('dispute_fees', $provider->value));
    }

    public function customerBalance(string $residency): AccountReference
    {
        return new AccountReference(AccountType::Liability, AccountCode::dimensioned('customer_balance', $residency));
    }

    public function taxLiability(string $code): AccountReference
    {
        return new AccountReference(AccountType::Liability, AccountCode::dimensioned('tax_liability', $code));
    }

    public function badDebt(): AccountReference
    {
        return new AccountReference(AccountType::Expense, 'bad_debt');
    }

    public function waivers(): AccountReference
    {
        return new AccountReference(AccountType::Expense, 'waivers');
    }

    public function goodwillCredits(): AccountReference
    {
        return new AccountReference(AccountType::Expense, 'goodwill_credits');
    }

    public function creditNotes(): AccountReference
    {
        return new AccountReference(AccountType::ContraIncome, 'credit_notes');
    }

    public function refunds(): AccountReference
    {
        return new AccountReference(AccountType::ContraIncome, 'refunds');
    }

    public function chargebacks(): AccountReference
    {
        return new AccountReference(AccountType::ContraIncome, 'chargebacks');
    }

    public function clawbacks(): AccountReference
    {
        return new AccountReference(AccountType::ContraIncome, 'clawbacks');
    }

    public function commissionIncome(Provider $counterparty): AccountReference
    {
        return new AccountReference(AccountType::Income, AccountCode::dimensioned(
            'commission_income',
            $counterparty->value,
        ));
    }

    public function principalCreditor(Provider $principal): AccountReference
    {
        return new AccountReference(AccountType::Liability, AccountCode::dimensioned(
            'principal_creditor',
            $principal->value,
        ));
    }

    public function principalTaxCreditor(Provider $principal): AccountReference
    {
        return new AccountReference(AccountType::Liability, AccountCode::dimensioned(
            'principal_tax_creditor',
            $principal->value,
        ));
    }

    public function feeIncome(): AccountReference
    {
        return new AccountReference(AccountType::Income, 'fee_income');
    }
}
