<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\AgencyChart;
use JoelButcher\Billing\Contracts\Ledger\AgencyReversalSplit;
use JoelButcher\Billing\Contracts\Ledger\HoldingBasis;
use JoelButcher\Billing\Contracts\Ledger\JournalEntry;
use JoelButcher\Billing\Contracts\Ledger\JournalSource;
use JoelButcher\Billing\Contracts\Ledger\PrincipalTermsId;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\TaxSettlement;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\CreditNote;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\AgencyChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\AgencyComponents;
use JoelButcher\Billing\Core\Ledger\AgencyPostingPolicy;
use JoelButcher\Billing\Core\Ledger\AgencyReversalPolicy;
use JoelButcher\Billing\Core\Ledger\SegregatedAgencyChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\SingleBasis;
use JoelButcher\Billing\Infra\Ledger\PrincipalTerms;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Tax a principal settles itself: the placement routes it to the principal's tax
 * account, records that routing, and every reversal relieves the account the
 * placement booked.
 */
#[CoversClass(AgencyComponents::class)]
#[CoversClass(AgencyPostingPolicy::class)]
#[CoversClass(AgencyReversalPolicy::class)]
#[CoversClass(AgencyReversalSplit::class)]
final class AgencyTaxPassThroughTest extends TestCase
{
    private const int ELECTED_FROM = 1_798_761_600;

    /**
     * @param array<non-empty-string, TaxSettlement> $settlements
     */
    private static function placement(array $settlements = []): AgencyComponents
    {
        return new AgencyComponents(
            Provider::fromString('acme'),
            Money::of('6.60', 'GBP'),
            Money::zero('GBP'),
            Money::of('1.70', 'GBP'),
            [new TaxTotal('TAX', Money::of('0.90', 'GBP')), new TaxTotal('OTHER', Money::of('0.10', 'GBP'))],
            $settlements,
        );
    }

    private static function termsElectingTax(string $principal = 'acme'): PrincipalTerms
    {
        $repository = new EventSourcedAggregateRootRepository(PrincipalTerms::class, new InMemoryMessageRepository());
        $terms = $repository->retrieve(PrincipalTermsId::forPrincipal(Provider::fromString($principal)));
        $terms->electTaxPassThrough('TAX', Instant::of(self::ELECTED_FROM));

        return $terms;
    }

    /**
     * @return iterable<non-empty-string, array{AgencyChart}>
     */
    public static function charts(): iterable
    {
        yield 'agency chart' => [new AgencyChartOfAccounts()];
        yield 'segregated for customers' => [new SegregatedAgencyChartOfAccounts(
            new SingleBasis(HoldingBasis::Customers),
        )];
        yield 'segregated for a principal' => [
            new SegregatedAgencyChartOfAccounts(new SingleBasis(HoldingBasis::Principal)),
        ];
    }

    #[Test]
    public function everyCodeIsSettledByTheAgentUnlessRouted(): void
    {
        $components = self::placement(['TAX' => TaxSettlement::Principal]);

        self::assertSame(TaxSettlement::Principal, $components->settlementOf('TAX'));
        self::assertSame(TaxSettlement::Agent, $components->settlementOf('OTHER'));
        self::assertSame(TaxSettlement::Agent, self::placement()->settlementOf('TAX'));
    }

    #[Test]
    public function routingACodeToTheAgentExplicitlyIsTheSameAsLeavingItOut(): void
    {
        self::assertEquals(self::placement(), self::placement(['TAX' => TaxSettlement::Agent]));
        self::assertSame(
            ['TAX' => TaxSettlement::Principal],
            self::placement(['TAX' => TaxSettlement::Principal, 'OTHER' => TaxSettlement::Agent])->taxSettlements,
        );
    }

    #[Test]
    public function aRoutedCodeMustBeOneThePlacementCarries(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Tax code MISSING is routed, but the placement carries no tax under it.');

        self::placement(['MISSING' => TaxSettlement::Principal]);
    }

    #[Test]
    public function theTermsDecideEachCodesSettlementAtTheBookingInstant(): void
    {
        $terms = self::termsElectingTax();

        $before = self::placement()->settledUnder($terms, Instant::of(self::ELECTED_FROM - 1));
        $from = self::placement()->settledUnder($terms, Instant::of(self::ELECTED_FROM));

        self::assertEquals(self::placement(), $before);
        self::assertEquals(self::placement(['TAX' => TaxSettlement::Principal]), $from);
    }

    #[Test]
    public function anotherPrincipalsTermsAreRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Placements for principal acme are settled under principal_terms:acme, not principal_terms:other.',
        );

        self::placement()->settledUnder(self::termsElectingTax('other'), Instant::of(self::ELECTED_FROM));
    }

    #[Test]
    #[DataProvider('charts')]
    public function taxThePrincipalSettlesIsBookedToItsOwnAccountApartFromTheShare(AgencyChart $chart): void
    {
        $entry = new AgencyPostingPolicy()->postPlacement(
            JournalSource::fromEvent('billing.order.placed:usage-1'),
            Instant::of(self::ELECTED_FROM),
            self::placement(['TAX' => TaxSettlement::Principal]),
            $chart,
        );

        self::assertSame(
            [
                'Dr accounts_receivable 9.30',
                'Cr principal_creditor:acme 6.60',
                'Cr commission_income:acme 1.70',
                'Cr principal_tax_creditor:acme 0.90',
                'Cr tax_liability:OTHER 0.10',
            ],
            self::describe($entry),
        );
    }

    #[Test]
    public function aReversalCarriesThePlacementsRoutingForEachCodeItRelieves(): void
    {
        $split = AgencyReversalPolicy::decide(
            self::placement(['TAX' => TaxSettlement::Principal]),
            [],
            self::reversal('4.65', '0.45', '0.05'),
        )->expect('a first reversal fits the placement');

        self::assertSame(['TAX' => TaxSettlement::Principal], $split->taxSettlements);
        self::assertSame(TaxSettlement::Agent, $split->settlementOf('OTHER'));
    }

    #[Test]
    public function aReversalOfAPlacementBookedToTheAgentCarriesNoRouting(): void
    {
        $split = AgencyReversalPolicy::decide(self::placement(), [], self::reversal('4.65', '0.45', '0.05'))->expect(
            'a first reversal fits the placement',
        );

        self::assertSame([], $split->taxSettlements);
    }

    #[Test]
    #[DataProvider('charts')]
    public function aReversalRelievesTheAccountThePlacementBooked(AgencyChart $chart): void
    {
        $reversal = self::reversal('9.30', '0.90', '0.10');
        $split = AgencyReversalPolicy::decide(
            self::placement(['TAX' => TaxSettlement::Principal]),
            [],
            $reversal,
        )->expect('a first reversal fits the placement');

        self::assertSame(
            [
                'Dr principal_creditor:acme 6.60',
                'Dr commission_income:acme 1.70',
                'Dr principal_tax_creditor:acme 0.90',
                'Dr tax_liability:OTHER 0.10',
                'Cr customer_balance:internal 9.30',
            ],
            self::describe(new AgencyPostingPolicy()->postReversal($reversal, $split, $chart)),
        );
    }

    #[Test]
    public function aSplitKeepsOnlyTheCodesThePrincipalSettles(): void
    {
        $split = new AgencyReversalSplit(
            TransactionId::fromString('txn-1'),
            Provider::fromString('acme'),
            Money::of('3.30', 'GBP'),
            Money::zero('GBP'),
            Money::of('0.85', 'GBP'),
            [new TaxTotal('TAX', Money::of('0.45', 'GBP')), new TaxTotal('OTHER', Money::of('0.05', 'GBP'))],
            ['TAX' => TaxSettlement::Principal, 'OTHER' => TaxSettlement::Agent],
        );

        self::assertSame(['TAX' => TaxSettlement::Principal], $split->taxSettlements);
        self::assertSame(TaxSettlement::Principal, $split->settlementOf('TAX'));
        self::assertSame(TaxSettlement::Agent, $split->settlementOf('OTHER'));
    }

    private static function reversal(string $amount, string $tax, string $other): Transaction
    {
        return new Transaction(
            TransactionId::fromString('txn-rev'),
            new CreditNote(),
            Money::of($amount, 'GBP'),
            new ExternalRef(Provider::fromString('stripe'), 'balance', 'bal-1'),
            new Provenance(ProvenanceType::CustomerBalance, 'cbal-1'),
            Instant::of(self::ELECTED_FROM + 100),
            [new TaxTotal('TAX', Money::of($tax, 'GBP')), new TaxTotal('OTHER', Money::of($other, 'GBP'))],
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

    private static function numericCodeCharge(): AgencyComponents
    {
        return new AgencyComponents(
            Provider::fromString('acme'),
            Money::of('6.60', 'GBP'),
            Money::zero('GBP'),
            Money::of('1.70', 'GBP'),
            [new TaxTotal('20', Money::of('0.90', 'GBP')), new TaxTotal('5', Money::of('0.10', 'GBP'))],
        );
    }

    #[Test]
    public function aNumericCodeSettledByTheAgentBooksToItsLiability(): void
    {
        $repository = new EventSourcedAggregateRootRepository(PrincipalTerms::class, new InMemoryMessageRepository());
        $terms = $repository->retrieve(PrincipalTermsId::forPrincipal(Provider::fromString('acme')));

        $components = self::numericCodeCharge()->settledUnder($terms, Instant::of(self::ELECTED_FROM));

        self::assertSame(TaxSettlement::Agent, $components->settlementOf('20'));
        self::assertSame(
            [
                'Dr accounts_receivable 9.30',
                'Cr principal_creditor:acme 6.60',
                'Cr commission_income:acme 1.70',
                'Cr tax_liability:20 0.90',
                'Cr tax_liability:5 0.10',
            ],
            self::describe(new AgencyPostingPolicy()->postPlacement(
                JournalSource::fromEvent('billing.order.placed:usage-1'),
                Instant::of(self::ELECTED_FROM),
                $components,
                new AgencyChartOfAccounts(),
            )),
        );
    }

    #[Test]
    public function aNumericCodeThePrincipalSettlesBooksToThePrincipalsTaxAccount(): void
    {
        $repository = new EventSourcedAggregateRootRepository(PrincipalTerms::class, new InMemoryMessageRepository());
        $terms = $repository->retrieve(PrincipalTermsId::forPrincipal(Provider::fromString('acme')));
        $terms->electTaxPassThrough('20', Instant::of(self::ELECTED_FROM));

        $components = self::numericCodeCharge()->settledUnder($terms, Instant::of(self::ELECTED_FROM));

        self::assertSame(TaxSettlement::Principal, $components->settlementOf('20'));
        self::assertSame(TaxSettlement::Agent, $components->settlementOf('5'));
        self::assertSame(
            [
                'Dr accounts_receivable 9.30',
                'Cr principal_creditor:acme 6.60',
                'Cr commission_income:acme 1.70',
                'Cr principal_tax_creditor:acme 0.90',
                'Cr tax_liability:5 0.10',
            ],
            self::describe(new AgencyPostingPolicy()->postPlacement(
                JournalSource::fromEvent('billing.order.placed:usage-1'),
                Instant::of(self::ELECTED_FROM),
                $components,
                new AgencyChartOfAccounts(),
            )),
        );
    }
}
