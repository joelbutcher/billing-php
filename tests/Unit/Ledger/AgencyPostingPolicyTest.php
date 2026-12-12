<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\AccountType;
use JoelButcher\Billing\Contracts\Ledger\AgencyChart;
use JoelButcher\Billing\Contracts\Ledger\AgencyReversalSplit;
use JoelButcher\Billing\Contracts\Ledger\HoldingBasis;
use JoelButcher\Billing\Contracts\Ledger\JournalEntry;
use JoelButcher\Billing\Contracts\Ledger\JournalLine;
use JoelButcher\Billing\Contracts\Ledger\JournalSource;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\CreditNote;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Refund;
use JoelButcher\Billing\Contracts\Ledger\UnbalancedJournalEntry;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\AgencyChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\AgencyComponents;
use JoelButcher\Billing\Core\Ledger\AgencyPostingPolicy;
use JoelButcher\Billing\Core\Ledger\AgencyReversalPolicy;
use JoelButcher\Billing\Core\Ledger\SegregatedAgencyChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\SingleBasis;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(AgencyPostingPolicy::class)]
#[CoversClass(AgencyComponents::class)]
#[CoversClass(AgencyReversalPolicy::class)]
#[CoversClass(AgencyReversalSplit::class)]
final class AgencyPostingPolicyTest extends TestCase
{
    private AgencyPostingPolicy $policy;
    private AgencyChart $chart;

    protected function setUp(): void
    {
        $this->policy = new AgencyPostingPolicy();
        $this->chart = new AgencyChartOfAccounts();
    }

    #[Test]
    public function owedOnwardCreditsAPrincipalLiabilityWhileOnlyFeeAndCommissionReachIncome(): void
    {
        $components = new AgencyComponents(
            Provider::fromString('acme_principal'),
            Money::of('80.00', 'GBP'),
            Money::of('15.00', 'GBP'),
            Money::of('5.00', 'GBP'),
        );

        $entry = $this->policy->postPlacement(
            JournalSource::fromEvent('billing.order.placed:txn-cm-1'),
            Instant::of(1_750_000_000),
            $components,
            $this->chart,
        );

        self::assertCount(4, $entry->lines);

        // Dr accounts_receivable for the full amount the customer owes.
        $debit = $entry->lines->at(0);
        self::assertTrue($debit->isDebit());
        self::assertSame('accounts_receivable', $debit->account->code);
        self::assertTrue($debit->amount->isEqualTo(Money::of('100.00', 'GBP')));

        $principal = $this->lineFor($entry->lines, 'principal_creditor:acme_principal');
        self::assertTrue($principal->isCredit());
        self::assertSame(AccountType::Liability, $principal->account->type);
        self::assertTrue($principal->amount->isEqualTo(Money::of('80.00', 'GBP')));

        // Only the agent's own fee and commission reach income.
        $fee = $this->lineFor($entry->lines, 'fee_income');
        self::assertSame(AccountType::Income, $fee->account->type);
        self::assertTrue($fee->amount->isEqualTo(Money::of('15.00', 'GBP')));

        // Dimensioned by the same counterparty as the liability above, so one entry answers both
        // what is owed to Acme and what was earned from Acme: the split a per-counterparty
        // reconciliation needs.
        $commission = $this->lineFor($entry->lines, 'commission_income:acme_principal');
        self::assertSame(AccountType::Income, $commission->account->type);
        self::assertTrue($commission->amount->isEqualTo(Money::of('5.00', 'GBP')));
        self::assertSame(
            $principal->account->code,
            'principal_creditor:acme_principal',
            'The liability and the commission must name the same counterparty.',
        );
    }

    #[Test]
    public function aZeroCommissionComponentPostsNoIncomeLineForIt(): void
    {
        $components = new AgencyComponents(
            Provider::fromString('acme_principal'),
            Money::of('90.00', 'GBP'),
            Money::of('10.00', 'GBP'),
            Money::zero('GBP'),
        );

        $entry = $this->policy->postPlacement(
            JournalSource::fromEvent('billing.order.placed:txn-cm-2'),
            Instant::of(1_750_000_000),
            $components,
            $this->chart,
        );

        self::assertCount(3, $entry->lines, 'A zero commission must not produce a commission_income line.');
    }

    #[Test]
    public function componentsMustShareOneCurrency(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new AgencyComponents(
            Provider::fromString('acme_principal'),
            Money::of('80.00', 'GBP'),
            Money::of('15.00', 'USD'),
            Money::of('5.00', 'GBP'),
        );
    }

    #[Test]
    public function theAmountOwedOnwardMustBePositive(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new AgencyComponents(
            Provider::fromString('acme_principal'),
            Money::zero('GBP'),
            Money::of('15.00', 'GBP'),
            Money::of('5.00', 'GBP'),
        );
    }

    #[Test]
    public function feeAndCommissionCannotBeNegative(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new AgencyComponents(
            Provider::fromString('acme_principal'),
            Money::of('80.00', 'GBP'),
            Money::of('-1.00', 'GBP'),
            Money::of('5.00', 'GBP'),
        );
    }

    #[Test]
    public function aTaxedPlacementBooksItsTaxApartFromThePrincipalsShare(): void
    {
        $entry = $this->policy->postPlacement(
            JournalSource::fromEvent('billing.order.placed:txn-cm-3'),
            Instant::of(1_750_000_000),
            self::taxedPlacement(),
            $this->chart,
        );

        self::assertSame(
            [
                'Dr accounts_receivable 9.20',
                'Cr principal_creditor:acme 6.60',
                'Cr commission_income:acme 1.70',
                'Cr tax_liability:TAX 0.90',
            ],
            self::describe($entry),
        );
    }

    #[Test]
    public function aZeroRatedCodeBooksNothingAtPlacement(): void
    {
        $entry = $this->policy->postPlacement(
            JournalSource::fromEvent('billing.order.placed:txn-cm-4'),
            Instant::of(1_750_000_000),
            new AgencyComponents(
                Provider::fromString('acme'),
                Money::of('6.60', 'GBP'),
                Money::zero('GBP'),
                Money::of('1.70', 'GBP'),
                [new TaxTotal('ZERO', Money::zero('GBP'))],
            ),
            $this->chart,
        );

        self::assertSame(
            ['Dr accounts_receivable 8.30', 'Cr principal_creditor:acme 6.60', 'Cr commission_income:acme 1.70'],
            self::describe($entry),
        );
    }

    #[Test]
    public function aFullReversalUnwindsEveryAccountThePlacementCredited(): void
    {
        $entry = $this->postReversal(self::reversal(new CreditNote(), '9.20', [new TaxTotal('TAX', Money::of(
            '0.90',
            'GBP',
        ))]), self::taxedPlacement(), $this->chart);

        self::assertSame(
            [
                'Dr principal_creditor:acme 6.60',
                'Dr commission_income:acme 1.70',
                'Dr tax_liability:TAX 0.90',
                'Cr customer_balance:internal 9.20',
            ],
            self::describe($entry),
        );
        self::assertTrue($entry->source->equals(JournalSource::fromTransaction(TransactionId::fromString('txn-rev'))));
        self::assertTrue($entry->occurredAt->isEqualTo(Instant::of(1_750_000_100)));
    }

    #[Test]
    public function aPartialReversalSplitsInThePlacedProportions(): void
    {
        $entry = $this->postReversal(self::reversal(new CreditNote(), '4.60', [new TaxTotal('TAX', Money::of(
            '0.45',
            'GBP',
        ))]), self::taxedPlacement(), $this->chart);

        self::assertSame(
            [
                'Dr principal_creditor:acme 3.30',
                'Dr commission_income:acme 0.85',
                'Dr tax_liability:TAX 0.45',
                'Cr customer_balance:internal 4.60',
            ],
            self::describe($entry),
        );
    }

    #[Test]
    public function aPennyTheSplitCannotDivideGoesToTheOnwardShareFirst(): void
    {
        $entry = $this->postReversal(
            self::reversal(new CreditNote(), '1.00'),
            new AgencyComponents(
                Provider::fromString('acme'),
                Money::of('1.00', 'GBP'),
                Money::of('1.00', 'GBP'),
                Money::of('1.00', 'GBP'),
            ),
            $this->chart,
        );

        self::assertSame(
            [
                'Dr principal_creditor:acme 0.34',
                'Dr fee_income 0.33',
                'Dr commission_income:acme 0.33',
                'Cr customer_balance:internal 1.00',
            ],
            self::describe($entry),
        );
    }

    #[Test]
    public function eachLeftoverPennyGoesToTheNextShareInTurn(): void
    {
        $entry = $this->postReversal(
            self::reversal(new CreditNote(), '0.02'),
            new AgencyComponents(
                Provider::fromString('acme'),
                Money::of('1.00', 'GBP'),
                Money::of('1.00', 'GBP'),
                Money::of('1.00', 'GBP'),
            ),
            $this->chart,
        );

        self::assertSame(
            ['Dr principal_creditor:acme 0.01', 'Dr fee_income 0.01', 'Cr customer_balance:internal 0.02'],
            self::describe($entry),
        );
    }

    #[Test]
    public function aRefundToTheCardCreditsTheGatewayItLeftThrough(): void
    {
        $entry = $this->postReversal(
            self::reversal(new Refund(), '8.30'),
            new AgencyComponents(
                Provider::fromString('acme'),
                Money::of('6.60', 'GBP'),
                Money::zero('GBP'),
                Money::of('1.70', 'GBP'),
            ),
            new SegregatedAgencyChartOfAccounts(new SingleBasis(HoldingBasis::Principal)),
        );

        self::assertSame(
            ['Dr principal_creditor:acme 6.60', 'Dr commission_income:acme 1.70', 'Cr gateway_clearing:stripe 8.30'],
            self::describe($entry),
        );
    }

    #[Test]
    public function aReversalThatIsAllTaxReliefPostsOnlyTheTax(): void
    {
        $entry = $this->postReversal(self::reversal(new CreditNote(), '0.90', [
            new TaxTotal('TAX', Money::of('0.90', 'GBP')),
            new TaxTotal('ZERO', Money::zero('GBP')),
        ]), self::taxedPlacement(), $this->chart);

        self::assertSame(['Dr tax_liability:TAX 0.90', 'Cr customer_balance:internal 0.90'], self::describe($entry));
    }

    #[Test]
    public function aSplitDecidedForAnotherTransactionIsRefused(): void
    {
        $split = AgencyReversalPolicy::decide(self::taxedPlacement(), [], self::reversal(
            new CreditNote(),
            '9.20',
            [new TaxTotal('TAX', Money::of('0.90', 'GBP'))],
        ))->expect('a first reversal fits the placement');
        $other = new Transaction(
            TransactionId::fromString('txn-other'),
            new CreditNote(),
            Money::of('9.20', 'GBP'),
            new ExternalRef(Provider::fromString('stripe'), 'ref', 'ext-other'),
            new Provenance(ProvenanceType::Refund, 'customer-1'),
            Instant::of(1_750_000_100),
            [new TaxTotal('TAX', Money::of('0.90', 'GBP'))],
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A split decided for transaction txn-rev cannot post transaction txn-other.');

        $this->policy->postReversal($other, $split, $this->chart);
    }

    #[Test]
    public function aSplitThatDoesNotAddUpToTheTransactionCannotBalance(): void
    {
        $split = new AgencyReversalSplit(
            TransactionId::fromString('txn-rev'),
            Provider::fromString('acme'),
            Money::of('1.00', 'GBP'),
            Money::zero('GBP'),
            Money::zero('GBP'),
        );

        $this->expectException(UnbalancedJournalEntry::class);

        $this->policy->postReversal(self::reversal(new CreditNote(), '2.00'), $split, $this->chart);
    }

    #[Test]
    public function theTotalIncludesTheTax(): void
    {
        $components = self::taxedPlacement();

        self::assertTrue($components->total()->isEqualTo(Money::of('9.20', 'GBP')));
        self::assertTrue($components->netOfTax()->isEqualTo(Money::of('8.30', 'GBP')));
        self::assertTrue($components->taxTotal()->isEqualTo(Money::of('0.90', 'GBP')));
        self::assertTrue($components->taxFor('TAX')->isEqualTo(Money::of('0.90', 'GBP')));
        self::assertTrue($components->taxFor('VAT')->isZero());
    }

    #[Test]
    public function taxMustShareTheComponentsCurrency(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Agency components must share a single currency.');

        new AgencyComponents(
            Provider::fromString('acme'),
            Money::of('6.60', 'GBP'),
            Money::zero('GBP'),
            Money::zero('GBP'),
            [new TaxTotal('TAX', Money::of('0.90', 'EUR'))],
        );
    }

    #[Test]
    public function placementTaxCannotBeNegative(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Tax code TAX cannot be negative on a placement.');

        new AgencyComponents(
            Provider::fromString('acme'),
            Money::of('6.60', 'GBP'),
            Money::zero('GBP'),
            Money::zero('GBP'),
            [new TaxTotal('TAX', Money::of('-0.01', 'GBP'))],
        );
    }

    #[Test]
    public function aTaxCodeAppearsOnceOnAPlacement(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Tax code TAX appears twice on one placement; a breakdown is totalled by code.');

        new AgencyComponents(
            Provider::fromString('acme'),
            Money::of('6.60', 'GBP'),
            Money::zero('GBP'),
            Money::zero('GBP'),
            [new TaxTotal('TAX', Money::of('0.45', 'GBP')), new TaxTotal('TAX', Money::of('0.45', 'GBP'))],
        );
    }

    /**
     * Decides the split the placement's stream would record for a first reversal,
     * then posts from it.
     */
    private function postReversal(Transaction $reversal, AgencyComponents $placed, AgencyChart $chart): JournalEntry
    {
        return $this->policy->postReversal(
            $reversal,
            AgencyReversalPolicy::decide($placed, [], $reversal)->expect('a first reversal fits the placement'),
            $chart,
        );
    }

    private static function taxedPlacement(): AgencyComponents
    {
        return new AgencyComponents(
            Provider::fromString('acme'),
            Money::of('6.60', 'GBP'),
            Money::zero('GBP'),
            Money::of('1.70', 'GBP'),
            [new TaxTotal('TAX', Money::of('0.90', 'GBP'))],
        );
    }

    /**
     * @param list<TaxTotal> $taxes
     */
    private static function reversal(
        TransactionType $type,
        string $amount,
        array $taxes = [],
        string $currency = 'GBP',
    ): Transaction {
        return new Transaction(
            TransactionId::fromString('txn-rev'),
            $type,
            Money::of($amount, $currency),
            new ExternalRef(Provider::fromString('stripe'), 'ref', 'ext-rev'),
            new Provenance(ProvenanceType::Refund, 'customer-1'),
            Instant::of(1_750_000_100),
            $taxes,
        );
    }

    /**
     * @return list<string>
     */
    private static function describe(JournalEntry $entry): array
    {
        $lines = [];

        foreach ($entry->lines as $line) {
            $lines[] = ($line->isDebit() ? 'Dr ' : 'Cr ') . $line->account->code . ' ' . $line->amount->getAmount();
        }

        return $lines;
    }

    /**
     * @param \Psl\Collection\VectorInterface<JournalLine> $lines
     */
    private function lineFor(\Psl\Collection\VectorInterface $lines, string $code): JournalLine
    {
        foreach ($lines as $line) {
            if ($line->account->code === $code) {
                return $line;
            }
        }

        self::fail("No journal line posts to {$code}.");
    }
}
