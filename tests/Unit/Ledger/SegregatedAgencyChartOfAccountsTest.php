<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use Closure;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\AccountReference;
use JoelButcher\Billing\Contracts\Ledger\AccountType;
use JoelButcher\Billing\Contracts\Ledger\AgencyChart;
use JoelButcher\Billing\Contracts\Ledger\ChartOfAccounts;
use JoelButcher\Billing\Contracts\Ledger\HoldingBasis;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Payout;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\AgencyChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\BasisPerProvider;
use JoelButcher\Billing\Core\Ledger\SegregatedAgencyChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\SingleBasis;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(SegregatedAgencyChartOfAccounts::class)]
final class SegregatedAgencyChartOfAccountsTest extends TestCase
{
    #[Test]
    public function itIsAAgencyChart(): void
    {
        self::assertInstanceOf(AgencyChart::class, self::chart());
    }

    #[Test]
    public function customerMoneySitsInACustomerMoneyAccount(): void
    {
        $account = self::chart()->bankOn(HoldingBasis::Customers, 'gbp');

        self::assertSame('customer_money_bank:gbp', $account->code);
        self::assertSame(AccountType::Asset, $account->type);
    }

    #[Test]
    public function moneyHeldAsThePrincipalsAgentSitsInAPrincipalMoneyAccount(): void
    {
        $account = self::chart()->bankOn(HoldingBasis::Principal, 'gbp');

        self::assertSame('principal_money_bank:gbp', $account->code);
        self::assertSame(AccountType::Asset, $account->type);
    }

    #[Test]
    public function theFirmsOwnMoneySitsInAnOperatingAccount(): void
    {
        $account = self::chart()->bankOn(HoldingBasis::Own, 'gbp');

        self::assertSame('operating_bank:gbp', $account->code);
        self::assertSame(AccountType::Asset, $account->type);
    }

    #[Test]
    public function aBankWithNoBasisIsTheOperatingAccount(): void
    {
        $account = self::chart()->bank('gbp');

        self::assertSame('operating_bank:gbp', $account->code);
        self::assertSame(AccountType::Asset, $account->type);
    }

    #[Test]
    public function itResolvesEachTransactionsBasisThroughItsRouting(): void
    {
        $chart = new SegregatedAgencyChartOfAccounts(
            new BasisPerProvider()
                ->route('stripe', HoldingBasis::Customers)
                ->route('acme', HoldingBasis::Principal),
        );

        self::assertSame(HoldingBasis::Customers, $chart->basisFor(self::transaction('stripe')));
        self::assertSame(HoldingBasis::Principal, $chart->basisFor(self::transaction('acme')));
    }

    #[Test]
    public function aBankNeedsAReference(): void
    {
        $this->expectException(InvalidArgumentException::class);

        self::chart()->bankOn(HoldingBasis::Customers, ''); // @phpstan-ignore argument.type
    }

    /**
     * @param Closure(ChartOfAccounts&AgencyChart): AccountReference $role
     */
    #[Test]
    #[DataProvider('sharedRoles')]
    public function everyOtherRoleMatchesTheAgencyChart(Closure $role): void
    {
        self::assertEquals($role(new AgencyChartOfAccounts()), $role(self::chart()));
    }

    /**
     * @return iterable<string, array{Closure(ChartOfAccounts&AgencyChart): AccountReference}>
     */
    public static function sharedRoles(): iterable
    {
        $acme = Provider::fromString('acme');

        yield 'accounts receivable' => [static fn(AgencyChart $c) => $c->accountsReceivable()];
        yield 'gateway clearing' => [static fn(AgencyChart $c) => $c->gatewayClearing($acme)];
        yield 'finance clearing' => [static fn(AgencyChart $c) => $c->lenderClearing($acme)];
        yield 'revenue' => [static fn(AgencyChart $c) => $c->revenue()];
        yield 'deferred revenue' => [static fn(AgencyChart $c) => $c->deferredRevenue()];
        yield 'revenue for category' => [static fn(AgencyChart $c) => $c->revenueForCategory('cat')];
        yield 'gateway fees' => [static fn(AgencyChart $c) => $c->gatewayFees($acme)];
        yield 'dispute fees' => [static fn(AgencyChart $c) => $c->disputeFees($acme)];
        yield 'customer balance' => [static fn(AgencyChart $c) => $c->customerBalance('internal')];
        yield 'tax liability' => [static fn(AgencyChart $c) => $c->taxLiability('VAT_STD')];
        yield 'bad debt' => [static fn(AgencyChart $c) => $c->badDebt()];
        yield 'goodwill' => [static fn(AgencyChart $c) => $c->goodwillCredits()];
        yield 'waivers' => [static fn(AgencyChart $c) => $c->waivers()];
        yield 'credit notes' => [static fn(AgencyChart $c) => $c->creditNotes()];
        yield 'refunds' => [static fn(AgencyChart $c) => $c->refunds()];
        yield 'chargebacks' => [static fn(AgencyChart $c) => $c->chargebacks()];
        yield 'clawbacks' => [static fn(AgencyChart $c) => $c->clawbacks()];
        yield 'commission income' => [static fn(AgencyChart $c) => $c->commissionIncome($acme)];
        yield 'principal creditor' => [static fn(AgencyChart $c) => $c->principalCreditor($acme)];
        yield 'principal tax creditor' => [static fn(AgencyChart $c) => $c->principalTaxCreditor($acme)];
        yield 'fee income' => [static fn(AgencyChart $c) => $c->feeIncome()];
    }

    private static function chart(): SegregatedAgencyChartOfAccounts
    {
        return new SegregatedAgencyChartOfAccounts(new SingleBasis(HoldingBasis::Customers));
    }

    /** @param non-empty-string $provider */
    private static function transaction(string $provider): Transaction
    {
        return new Transaction(
            TransactionId::fromString('txn-1'),
            new Payout(),
            Money::of('42.00', 'GBP'),
            new ExternalRef(Provider::fromString($provider), 'payout', 'po_1'),
            new Provenance(ProvenanceType::Payment, 'po_1'),
            Instant::of(1_750_000_000),
        );
    }
}
