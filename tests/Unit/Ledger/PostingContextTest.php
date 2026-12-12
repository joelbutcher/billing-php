<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use Closure;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\AccountPair;
use JoelButcher\Billing\Contracts\Ledger\AccountReference;
use JoelButcher\Billing\Contracts\Ledger\AccountType;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\HoldingBasis;
use JoelButcher\Billing\Contracts\Ledger\PayoutBankRouting;
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Payout;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\PrincipalRemittance;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\PrincipalTaxRemittance;
use JoelButcher\Billing\Contracts\Ledger\UnroutablePayout;
use JoelButcher\Billing\Contracts\Ledger\UnsupportedTransactionType;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\AgencyChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\BankPerCurrency;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\SegregatedAgencyChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\SingleBank;
use JoelButcher\Billing\Core\Ledger\SingleBasis;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(PostingContext::class)]
final class PostingContextTest extends TestCase
{
    #[Test]
    public function itExposesTheTransactionAndChartItWasBuiltFrom(): void
    {
        $transaction = $this->transaction('stripe', 'GBP');
        $chart = new DefaultChartOfAccounts();

        $context = new PostingContext($transaction, $chart, new SingleBank(), 'internal');

        self::assertSame($transaction, $context->transaction);
        self::assertSame($chart, $context->chart);
    }

    #[Test]
    public function thePrincipalCreditorIsDimensionedByTheTransactionsCounterparty(): void
    {
        $context = new PostingContext(
            $this->transaction('acme_principal', 'GBP', new PrincipalRemittance()),
            new AgencyChartOfAccounts(),
            new SingleBank(),
            'internal',
        );

        self::assertSame('principal_creditor:acme_principal', $context->principalCreditor()->code);
    }

    #[Test]
    public function aChartWithNoPrincipalAccountRefusesThePrincipalCreditorRole(): void
    {
        $context = new PostingContext(
            $this->transaction('acme_principal', 'GBP', new PrincipalRemittance()),
            new DefaultChartOfAccounts(),
            new SingleBank(),
            'internal',
        );

        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage(
            'Transaction type "principal_remittance" moves money owed onward to a principal and needs a chart with a '
            . 'principal account; '
            . DefaultChartOfAccounts::class
            . ' has none.',
        );

        $context->principalCreditor();
    }

    #[Test]
    public function thePrincipalTaxCreditorIsDimensionedByTheTransactionsCounterparty(): void
    {
        $context = new PostingContext(
            $this->transaction('acme', 'GBP', new PrincipalTaxRemittance()),
            new AgencyChartOfAccounts(),
            new SingleBank(),
            'internal',
        );

        self::assertSame('principal_tax_creditor:acme', $context->principalTaxCreditor()->code);
        self::assertSame(AccountType::Liability, $context->principalTaxCreditor()->type);
    }

    #[Test]
    public function aChartWithNoPrincipalAccountRefusesThePrincipalTaxCreditorRole(): void
    {
        $context = new PostingContext(
            $this->transaction('acme', 'GBP', new PrincipalTaxRemittance()),
            new DefaultChartOfAccounts(),
            new SingleBank(),
            'internal',
        );

        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage(
            'Transaction type "principal_tax_remittance" moves money owed onward to a principal and needs a chart '
            . 'with a principal account; '
            . DefaultChartOfAccounts::class
            . ' has none.',
        );

        $context->principalTaxCreditor();
    }

    /**
     * @return iterable<non-empty-string, array{Closure(PostingContext): AccountReference, non-empty-string}>
     */
    public static function providerDimensionedRoles(): iterable
    {
        yield 'gateway clearing' => [
            static fn(PostingContext $context): AccountReference => $context->gatewayClearing(),
            'gateway_clearing:acme_lender',
        ];
        yield 'gateway fees' => [
            static fn(PostingContext $context): AccountReference => $context->gatewayFees(),
            'gateway_fees:acme_lender',
        ];
        yield 'dispute fees' => [
            static fn(PostingContext $context): AccountReference => $context->disputeFees(),
            'dispute_fees:acme_lender',
        ];
        yield 'finance clearing' => [
            static fn(PostingContext $context): AccountReference => $context->lenderClearing(),
            'lender_clearing:acme_lender',
        ];
        yield 'commission income' => [
            static fn(PostingContext $context): AccountReference => $context->commissionIncome(),
            'commission_income:acme_lender',
        ];
    }

    /**
     * @param Closure(PostingContext): AccountReference $role
     */
    #[Test]
    #[DataProvider('providerDimensionedRoles')]
    public function aProviderDimensionedRoleIsDimensionedByTheProviderTheMoneyMovedThrough(
        Closure $role,
        string $expectedCode,
    ): void {
        $context = new PostingContext(
            $this->transaction('acme_lender', 'GBP'),
            new DefaultChartOfAccounts(),
            new SingleBank(),
            'internal',
        );

        self::assertSame($expectedCode, $role($context)->code);
    }

    #[Test]
    public function theCustomerBalanceIsDimensionedByTheSuppliedResidency(): void
    {
        $context = new PostingContext(
            $this->transaction('stripe', 'GBP'),
            new DefaultChartOfAccounts(),
            new SingleBank(),
            'gateway:stripe',
        );

        self::assertSame('customer_balance:gateway:stripe', $context->customerBalance()->code);
    }

    #[Test]
    public function anEmptyResidencyIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A balance residency cannot be empty.');

        new PostingContext($this->transaction('stripe', 'GBP'), new DefaultChartOfAccounts(), new SingleBank(), '');
    }

    #[Test]
    public function thePayoutBankIsResolvedThroughTheRoutingForThisTransaction(): void
    {
        $routing = new BankPerCurrency()
            ->route('GBP', 'acme_bank_gbp')
            ->route('EUR', 'acme_bank_eur');
        $chart = new DefaultChartOfAccounts();

        $gbp = new PostingContext($this->transaction('stripe', 'GBP'), $chart, $routing, 'internal');
        $eur = new PostingContext($this->transaction('stripe', 'EUR'), $chart, $routing, 'internal');

        self::assertSame('bank:acme_bank_gbp', $gbp->payoutBank()->code);
        self::assertSame('bank:acme_bank_eur', $eur->payoutBank()->code);
    }

    #[Test]
    public function anUnroutableBankRefusesOnlyWhenThePayoutBankIsAskedFor(): void
    {
        // A routing with no account for this currency must not stop a context
        // being built for a charge or a fee, which have no bank leg at all.
        $context = new PostingContext(
            $this->transaction('stripe', 'GBP'),
            new DefaultChartOfAccounts(),
            new BankPerCurrency(),
            'internal',
        );

        self::assertSame('customer_balance:internal', $context->customerBalance()->code);

        $this->expectException(UnroutablePayout::class);

        $context->payoutBank();
    }

    #[Test]
    public function aForwardTypePostsItsDeclaredPairAsIs(): void
    {
        $posted = $this->contextFor($this->typeRunning(Direction::Forward))->postingPair();

        self::assertSame('gateway_fees:stripe', $posted->debit->code);
        self::assertSame('gateway_clearing:stripe', $posted->credit->code);
    }

    #[Test]
    public function aReverseTypePostsItsDeclaredPairWithTheSidesSwapped(): void
    {
        // The declared pair's `debit` is the account a Reverse type *credits*;
        // the posting pair is the one whose sides mean debited and credited.
        $posted = $this->contextFor($this->typeRunning(Direction::Reverse))->postingPair();

        self::assertSame('gateway_clearing:stripe', $posted->debit->code);
        self::assertSame('gateway_fees:stripe', $posted->credit->code);
    }

    #[Test]
    public function theTypeDeclaresItsPairAgainstThisContext(): void
    {
        $probe = new class implements TransactionType {
            public function wireName(): string
            {
                return 'context_probe';
            }

            public function direction(): Direction
            {
                return Direction::Forward;
            }

            public function forwardPair(PostingContext $context): AccountPair
            {
                return new AccountPair($context->customerBalance(), $context->gatewayClearing());
            }
        };

        $posted = new PostingContext(
            $this->transaction('acme_lender', 'GBP', $probe),
            new DefaultChartOfAccounts(),
            new SingleBank(),
            'gateway:acme_lender',
        )->postingPair();

        self::assertSame('customer_balance:gateway:acme_lender', $posted->debit->code);
        self::assertSame('gateway_clearing:acme_lender', $posted->credit->code);
    }

    #[Test]
    public function onASegregatedChartThePayoutBankIsTheAccountItsBasisRequires(): void
    {
        $customers = $this->segregated(HoldingBasis::Customers)->payoutBank();
        $agent = $this->segregated(HoldingBasis::Principal)->payoutBank();
        $own = $this->segregated(HoldingBasis::Own)->payoutBank();

        self::assertSame('customer_money_bank:default', $customers->code);
        self::assertSame('principal_money_bank:default', $agent->code);
        self::assertSame('operating_bank:default', $own->code);
    }

    #[Test]
    public function aChartWithOneKindOfBankHasNoBasisToApply(): void
    {
        $context = new PostingContext(
            $this->transaction('stripe', 'GBP', new Payout()),
            new AgencyChartOfAccounts(),
            new SingleBank(),
            'internal',
        );

        self::assertSame('held_money_bank:default', $context->payoutBank()->code);
    }

    #[Test]
    public function theOperatingBankIsTheBusinesssOwnAccountUnderTheRoutedReference(): void
    {
        $context = $this->segregated(HoldingBasis::Customers, new BankPerCurrency(['GBP' => 'gbp']));

        self::assertSame('operating_bank:gbp', $context->operatingBank()->code);
    }

    #[Test]
    public function theHeldBankIsTheAccountHoldingMoneyForOthersOnTheTransactionsBasis(): void
    {
        self::assertSame('customer_money_bank:default', $this->segregated(HoldingBasis::Customers)->heldBank()->code);
        self::assertSame('principal_money_bank:default', $this->segregated(HoldingBasis::Principal)->heldBank()->code);
    }

    #[Test]
    public function theHeldBankRefusesMoneyRoutedToTheOwnBasis(): void
    {
        $this->expectException(UnroutablePayout::class);
        $this->expectExceptionMessage(
            'Transaction type "payout" moves money held for others, but its money is routed to the Own basis.',
        );

        $this->segregated(HoldingBasis::Own)->heldBank();
    }

    /**
     * @param Closure(PostingContext): AccountReference $role
     */
    #[Test]
    #[DataProvider('segregatedRoles')]
    public function aChartWithOneKindOfBankRefusesTheSegregatedRoles(Closure $role): void
    {
        $context = new PostingContext(
            $this->transaction('stripe', 'GBP', new Payout()),
            new AgencyChartOfAccounts(),
            new SingleBank(),
            'internal',
        );

        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage(
            'Transaction type "payout" moves money between the operating account and money held for others, and '
            . 'needs a chart that keeps them apart; '
            . AgencyChartOfAccounts::class
            . ' does not.',
        );

        $role($context);
    }

    /**
     * @return iterable<string, array{Closure(PostingContext): AccountReference}>
     */
    public static function segregatedRoles(): iterable
    {
        yield 'operating bank' => [static fn(PostingContext $context) => $context->operatingBank()];
        yield 'held bank' => [static fn(PostingContext $context) => $context->heldBank()];
    }

    private function segregated(HoldingBasis $basis, PayoutBankRouting $banks = new SingleBank()): PostingContext
    {
        return new PostingContext(
            $this->transaction('stripe', 'GBP', new Payout()),
            new SegregatedAgencyChartOfAccounts(new SingleBasis($basis)),
            $banks,
            'internal',
        );
    }

    private function contextFor(TransactionType $type): PostingContext
    {
        return new PostingContext(
            $this->transaction('stripe', 'GBP', $type),
            new DefaultChartOfAccounts(),
            new SingleBank(),
            'internal',
        );
    }

    private function typeRunning(Direction $direction): TransactionType
    {
        return new readonly class($direction) implements TransactionType {
            public function __construct(
                private Direction $direction,
            ) {}

            public function wireName(): string
            {
                return 'probe';
            }

            public function direction(): Direction
            {
                return $this->direction;
            }

            public function forwardPair(PostingContext $context): AccountPair
            {
                return new AccountPair(
                    new AccountReference(AccountType::Expense, 'gateway_fees:stripe'),
                    new AccountReference(AccountType::Asset, 'gateway_clearing:stripe'),
                );
            }
        };
    }

    private function transaction(string $provider, string $currency, TransactionType $type = new Payout()): Transaction
    {
        return new Transaction(
            TransactionId::fromString('txn-1'),
            $type,
            Money::of('42.00', $currency),
            new ExternalRef(Provider::fromString($provider), 'payout', 'po_1'),
            new Provenance(ProvenanceType::Settlement, 'set_1'),
            Instant::of(1_750_000_000),
        );
    }
}
