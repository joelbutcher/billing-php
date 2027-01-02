<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use JoelButcher\Billing\Contracts\Ledger\ChartOfAccounts;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Ledger\Contracts\AccountType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Exception\InvariantViolationException;

#[CoversClass(DefaultChartOfAccounts::class)]
final class DefaultChartOfAccountsTest extends TestCase
{
    private DefaultChartOfAccounts $chart;

    protected function setUp(): void
    {
        $this->chart = new DefaultChartOfAccounts();
    }

    #[Test]
    public function itIsAChartOfAccounts(): void
    {
        self::assertInstanceOf(ChartOfAccounts::class, $this->chart);
    }

    #[Test]
    public function accountsReceivableIsAnAsset(): void
    {
        $account = $this->chart->accountsReceivable();

        self::assertSame('accounts_receivable', $account->code);
        self::assertSame(AccountType::Asset, $account->type);
    }

    #[Test]
    public function gatewayClearingIsDimensionedByProviderAndIsAnAsset(): void
    {
        $account = $this->chart->gatewayClearing(Provider::fromString('stripe'));

        self::assertSame('gateway_clearing:stripe', $account->code);
        self::assertSame(AccountType::Asset, $account->type);
    }

    #[Test]
    public function lenderClearingIsDimensionedByLenderAndIsAnAsset(): void
    {
        $account = $this->chart->lenderClearing(Provider::fromString('acme_lender'));

        self::assertSame('lender_clearing:acme_lender', $account->code);
        self::assertSame(AccountType::Asset, $account->type);
    }

    #[Test]
    public function bankIsDimensionedByReferenceAndIsAnAsset(): void
    {
        $account = $this->chart->bank('acme_bank_gbp');

        self::assertSame('bank:acme_bank_gbp', $account->code);
        self::assertSame(AccountType::Asset, $account->type);
    }

    #[Test]
    public function revenueIsIncome(): void
    {
        $account = $this->chart->revenue();

        self::assertSame('revenue', $account->code);
        self::assertSame(AccountType::Income, $account->type);
    }

    #[Test]
    public function deferredRevenueIsALiability(): void
    {
        $account = $this->chart->deferredRevenue();

        self::assertSame('deferred_revenue', $account->code);
        self::assertSame(AccountType::Liability, $account->type);
    }

    #[Test]
    public function perCategoryRevenueIsReachableThroughTheChartContract(): void
    {
        $chart = $this->asContract();
        $account = $chart->revenueForCategory('subscriptions');

        self::assertSame('revenue:subscriptions', $account->code);
        self::assertSame(AccountType::Income, $account->type);
    }

    private function asContract(): ChartOfAccounts
    {
        return $this->chart;
    }

    #[Test]
    public function itRejectsAnEmptyBankReferenceRatherThanProduceAMalformedCode(): void
    {
        $this->expectException(InvariantViolationException::class);

        // Deliberately violates the non-empty-string contract to prove the runtime guard.
        $this->chart->bank(''); // @phpstan-ignore argument.type
    }

    #[Test]
    public function itRejectsAnEmptyResidencyRatherThanProduceAMalformedCode(): void
    {
        $this->expectException(InvariantViolationException::class);

        $this->chart->customerBalance(''); // @phpstan-ignore argument.type
    }

    #[Test]
    public function itRejectsAnEmptyRevenueCategoryRatherThanProduceAMalformedCode(): void
    {
        $this->expectException(InvariantViolationException::class);

        $this->chart->revenueForCategory(''); // @phpstan-ignore argument.type
    }

    #[Test]
    public function gatewayFeesAreDimensionedByProviderAndAreAnExpense(): void
    {
        $account = $this->chart->gatewayFees(Provider::fromString('stripe'));

        self::assertSame('gateway_fees:stripe', $account->code);
        self::assertSame(AccountType::Expense, $account->type);
    }

    #[Test]
    public function disputeFeesAreDimensionedByProviderAndAreAnExpense(): void
    {
        $account = $this->chart->disputeFees(Provider::fromString('stripe'));

        self::assertSame('dispute_fees:stripe', $account->code);
        self::assertSame(AccountType::Expense, $account->type);
    }

    #[Test]
    public function disputeFeesAreNotPooledWithGatewayProcessingFees(): void
    {
        // Scheme monitoring and the cost of losing a dispute are separate lines on
        // any real P&L; pooling them hides the dispute cost inside processing cost.
        self::assertNotSame(
            $this->chart->gatewayFees(Provider::fromString('stripe'))->code,
            $this->chart->disputeFees(Provider::fromString('stripe'))->code,
        );
    }

    #[Test]
    public function customerBalanceIsDimensionedByResidencyAndIsALiability(): void
    {
        $account = $this->chart->customerBalance('internal');

        self::assertSame('customer_balance:internal', $account->code);
        self::assertSame(AccountType::Liability, $account->type);
    }

    #[Test]
    public function taxLiabilityIsDimensionedByCodeAndIsALiability(): void
    {
        $account = $this->chart->taxLiability('VAT_STD');

        self::assertSame('tax_liability:VAT_STD', $account->code);
        self::assertSame(AccountType::Liability, $account->type);
    }

    #[Test]
    public function eachTaxCodeGetsItsOwnLiabilityAccount(): void
    {
        // A mixed-rate basket owes different amounts under different codes, and a
        // VAT return is filed per rate; pooling them loses the only split it needs.
        self::assertNotSame($this->chart->taxLiability('VAT_STD')->code, $this->chart->taxLiability('VAT_RED')->code);
    }

    #[Test]
    public function itRejectsAnEmptyTaxCodeRatherThanProduceAMalformedCode(): void
    {
        $this->expectException(InvariantViolationException::class);

        $this->chart->taxLiability(''); // @phpstan-ignore argument.type
    }

    #[Test]
    public function goodwillIsAnExpenseBecauseTheBusinessPaidForIt(): void
    {
        // A goodwill credit is a cost of keeping a customer, not a sale that
        // never happened. It never touches revenue in either direction.
        $account = $this->chart->goodwillCredits();

        self::assertSame('goodwill_credits', $account->code);
        self::assertSame(AccountType::Expense, $account->type);
    }

    #[Test]
    public function waiversIsAnExpenseBecauseTheBusinessChoseToAbsorbIt(): void
    {
        // A waived shortfall is a decision, not a failed collection, so it stays
        // out of bad_debt and out of revenue: the sale stands and the business pays.
        $account = $this->chart->waivers();

        self::assertSame('waivers', $account->code);
        self::assertSame(AccountType::Expense, $account->type);
    }

    #[Test]
    public function creditNotesAreContraIncomeBecauseTheySayASaleWasOverstated(): void
    {
        $account = $this->chart->creditNotes();

        self::assertSame('credit_notes', $account->code);
        self::assertSame(AccountType::ContraIncome, $account->type);
    }

    #[Test]
    public function badDebtIsAnExpenseAndNotAContraToIncome(): void
    {
        // A written-off debt does not mean the sale was overstated — it was a real
        // sale that was never paid for. The revenue stays recognised and the loss
        // sits in cost, which is what a bad-debt ratio is computed from.
        $account = $this->chart->badDebt();

        self::assertSame('bad_debt', $account->code);
        self::assertSame(AccountType::Expense, $account->type);
    }

    #[Test]
    public function refundsAreContraIncome(): void
    {
        $account = $this->chart->refunds();

        self::assertSame('refunds', $account->code);
        self::assertSame(AccountType::ContraIncome, $account->type);
    }

    #[Test]
    public function chargebacksAreContraIncome(): void
    {
        $account = $this->chart->chargebacks();

        self::assertSame('chargebacks', $account->code);
        self::assertSame(AccountType::ContraIncome, $account->type);
    }

    #[Test]
    public function clawbacksAreContraIncome(): void
    {
        $account = $this->chart->clawbacks();

        self::assertSame('clawbacks', $account->code);
        self::assertSame(AccountType::ContraIncome, $account->type);
    }

    #[Test]
    public function commissionIncomeIsDimensionedByLenderAndIsIncome(): void
    {
        $account = $this->chart->commissionIncome(Provider::fromString('acme_lender'));

        self::assertSame('commission_income:acme_lender', $account->code);
        self::assertSame(AccountType::Income, $account->type);
    }
}
