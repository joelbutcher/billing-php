<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger;

use JoelButcher\Billing\Contracts\Ledger\ChartOfAccounts;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Ledger\Contracts\AccountReference;
use JoelButcher\Ledger\Contracts\AccountType;
use JoelButcher\Ledger\Core\AccountCode;

final readonly class DefaultChartOfAccounts implements ChartOfAccounts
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
        return new AccountReference(AccountType::Asset, AccountCode::dimensioned('bank', $ref));
    }

    public function revenue(): AccountReference
    {
        return new AccountReference(AccountType::Income, 'revenue');
    }

    public function deferredRevenue(): AccountReference
    {
        return new AccountReference(AccountType::Liability, 'deferred_revenue');
    }

    public function revenueForCategory(string $category): AccountReference
    {
        return new AccountReference(AccountType::Income, AccountCode::dimensioned('revenue', $category));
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
}
