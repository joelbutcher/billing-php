<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use JoelButcher\Billing\Contracts\Ledger\AccountType;
use JoelButcher\Billing\Contracts\Ledger\ChartOfAccounts;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\AgencyChartOfAccounts;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(AgencyChartOfAccounts::class)]
final class AgencyChartOfAccountsTest extends TestCase
{
    private AgencyChartOfAccounts $chart;

    protected function setUp(): void
    {
        $this->chart = new AgencyChartOfAccounts();
    }

    #[Test]
    public function itIsAChartOfAccounts(): void
    {
        self::assertInstanceOf(ChartOfAccounts::class, $this->chart);
    }

    #[Test]
    public function moneyCollectedIsOwedOnwardSoTheBankIsAHeldMoneyBank(): void
    {
        $account = $this->chart->bank('acme_bank_held');

        self::assertSame('held_money_bank:acme_bank_held', $account->code);
        self::assertSame(AccountType::Asset, $account->type);
    }

    #[Test]
    public function theAgentsOwnIncomeAccountReplacesMerchantRevenue(): void
    {
        $account = $this->chart->revenue();

        self::assertSame('fee_income', $account->code);
        self::assertSame(AccountType::Income, $account->type);
    }

    #[Test]
    public function deferredFeeIncomeIsALiability(): void
    {
        $account = $this->chart->deferredRevenue();

        self::assertSame('deferred_fee_income', $account->code);
        self::assertSame(AccountType::Liability, $account->type);
    }

    #[Test]
    public function commissionIncomeIsDimensionedByTheCounterpartyItWasEarnedFrom(): void
    {
        // An agent earns commission *from* a principal, and the same journal entry credits
        // `principal_creditor:{principal}` for what is owed back to that same counterparty. Pooling
        // the income side leaves the ledger able to say what is owed to Acme but not what was earned
        // from them, which is exactly the split a per-counterparty reconciliation has to make.
        $account = $this->chart->commissionIncome(Provider::fromString('acme_principal'));

        self::assertSame('commission_income:acme_principal', $account->code);
        self::assertSame(AccountType::Income, $account->type);
    }

    #[Test]
    public function perCategoryRevenueIsTheAgentsOwnFeeIncome(): void
    {
        $account = $this->chart->revenueForCategory('advisory');

        self::assertSame('fee_income:advisory', $account->code);
        self::assertSame(AccountType::Income, $account->type);
    }

    #[Test]
    public function feeIncomeIsTheAgentsOwnIncomeAccount(): void
    {
        $account = $this->chart->feeIncome();

        self::assertSame('fee_income', $account->code);
        self::assertSame(AccountType::Income, $account->type);
    }

    #[Test]
    public function amountsOwedOnwardCreditAPrincipalCreditorLiability(): void
    {
        $account = $this->chart->principalCreditor(Provider::fromString('acme_principal'));

        self::assertSame('principal_creditor:acme_principal', $account->code);
        self::assertSame(AccountType::Liability, $account->type);
    }

    #[Test]
    public function taxThePrincipalSettlesCreditsAPrincipalTaxCreditorLiability(): void
    {
        $account = $this->chart->principalTaxCreditor(Provider::fromString('acme'));

        self::assertSame('principal_tax_creditor:acme', $account->code);
        self::assertSame(AccountType::Liability, $account->type);
    }

    #[Test]
    public function waiversIsAnExpense(): void
    {
        $account = $this->chart->waivers();

        self::assertSame('waivers', $account->code);
        self::assertSame(AccountType::Expense, $account->type);
    }

    #[Test]
    public function theSharedMerchantAccountsAreUnchanged(): void
    {
        self::assertSame('accounts_receivable', $this->chart->accountsReceivable()->code);
        self::assertSame(
            'gateway_clearing:stripe',
            $this->chart->gatewayClearing(Provider::fromString('stripe'))->code,
        );
        self::assertSame(
            'lender_clearing:acme_lender',
            $this->chart->lenderClearing(Provider::fromString('acme_lender'))->code,
        );
        self::assertSame('gateway_fees:stripe', $this->chart->gatewayFees(Provider::fromString('stripe'))->code);
        self::assertSame('dispute_fees:stripe', $this->chart->disputeFees(Provider::fromString('stripe'))->code);
        self::assertSame('customer_balance:internal', $this->chart->customerBalance('internal')->code);
        self::assertSame('refunds', $this->chart->refunds()->code);
        self::assertSame('chargebacks', $this->chart->chargebacks()->code);
        self::assertSame('clawbacks', $this->chart->clawbacks()->code);
        self::assertSame('tax_liability:VAT_STD', $this->chart->taxLiability('VAT_STD')->code);
        self::assertSame('goodwill_credits', $this->chart->goodwillCredits()->code);
        self::assertSame('credit_notes', $this->chart->creditNotes()->code);
        self::assertSame('bad_debt', $this->chart->badDebt()->code);
    }
}
