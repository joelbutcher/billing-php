<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\AgencyReversalRejection;
use JoelButcher\Billing\Contracts\Ledger\AgencyReversalRejectionReason;
use JoelButcher\Billing\Contracts\Ledger\AgencyReversalSplit;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\AdditionalCharge;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\CreditNote;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\AgencyComponents;
use JoelButcher\Billing\Core\Ledger\AgencyReversalPolicy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(AgencyReversalPolicy::class)]
#[CoversClass(AgencyReversalSplit::class)]
#[CoversClass(AgencyReversalRejection::class)]
final class AgencyReversalPolicyTest extends TestCase
{
    #[Test]
    public function aFirstReversalSplitsInThePlacedProportionsAndCarriesItsOwnTax(): void
    {
        $split = AgencyReversalPolicy::decide(self::taxedPlacement(), [], self::reversal('txn-1', '4.60', [self::tax(
            '0.45',
        )]))->expect('the reversal fits what is left');

        self::assertTrue($split->transaction->equals(TransactionId::fromString('txn-1')));
        self::assertTrue($split->principal->equals(Provider::fromString('acme')));
        self::assertSame(['3.30', '0.00', '0.85', 'TAX 0.45'], self::describe($split));
    }

    #[Test]
    public function aRunOfPartialReversalsEndsWithEveryShareExactlyGivenBack(): void
    {
        $placed = self::evenly();
        $earlier = [];
        $described = [];

        foreach (['txn-1', 'txn-2', 'txn-3'] as $id) {
            $split = AgencyReversalPolicy::decide($placed, $earlier, self::reversal($id, '1.00'))->expect(
                'the reversal fits what is left',
            );
            $earlier[] = $split;
            $described[] = self::describe($split);
        }

        self::assertSame(
            [
                ['0.34', '0.33', '0.33'],
                ['0.34', '0.33', '0.33'],
                ['0.32', '0.34', '0.34'],
            ],
            $described,
        );
    }

    #[Test]
    public function eachLeftoverPennyGoesToTheNextShareInTurn(): void
    {
        $split = AgencyReversalPolicy::decide(self::evenly(), [], self::reversal('txn-1', '0.02'))->expect(
            'the reversal fits what is left',
        );

        self::assertSame(['0.01', '0.01', '0.00'], self::describe($split));
    }

    #[Test]
    public function aPennySkipsAShareWithNothingLeft(): void
    {
        $earlier = [self::split('txn-0', '1.00', '0.00', '0.00')];

        $split = AgencyReversalPolicy::decide(self::evenly(), $earlier, self::reversal('txn-1', '0.01'))->expect(
            'the reversal fits what is left',
        );

        self::assertSame(['0.00', '0.01', '0.00'], self::describe($split));
    }

    #[Test]
    public function aReversalThatIsAllTaxReliefGivesBackNoShareEvenWhenNoneIsLeft(): void
    {
        $earlier = [self::split('txn-0', '6.60', '0.00', '1.70')];

        $split = AgencyReversalPolicy::decide(self::taxedPlacement(), $earlier, self::reversal(
            'txn-1',
            '0.90',
            [self::tax('0.90')],
        ))->expect('the reversal fits what is left');

        self::assertSame(['0.00', '0.00', '0.00', 'TAX 0.90'], self::describe($split));
    }

    #[Test]
    public function exactlyWhatIsLeftCanStillBeGivenBack(): void
    {
        $earlier = [
            self::split('txn-0', '3.30', '0.00', '0.85', '0.45'),
            self::split('txn-1', '1.65', '0.00', '0.45', '0.25'),
        ];

        $split = AgencyReversalPolicy::decide(self::taxedPlacement(), $earlier, self::reversal(
            'txn-2',
            '2.25',
            [self::tax('0.20')],
        ))->expect('the reversal fits what is left');

        self::assertSame(['1.65', '0.00', '0.40', 'TAX 0.20'], self::describe($split));
    }

    #[Test]
    public function aReversalBeyondWhatEarlierOnesLeftIsRejectedOnItsNet(): void
    {
        $earlier = [
            self::split('txn-0', '3.30', '0.00', '0.85', '0.45'),
            self::split('txn-1', '1.65', '0.00', '0.45', '0.25'),
        ];

        $rejection = AgencyReversalPolicy::decide(self::taxedPlacement(), $earlier, self::reversal(
            'txn-2',
            '2.26',
            [self::tax('0.20')],
        ))->expectErr('the reversal exceeds what is left');

        self::assertSame(AgencyReversalRejectionReason::NetExceedsRemaining, $rejection->reason);
        self::assertTrue($rejection->requested->isEqualTo(Money::of('2.06', 'GBP')));
        self::assertTrue($rejection->remaining->isEqualTo(Money::of('2.05', 'GBP')));
        self::assertSame(
            'A reversal of GBP 2.06 net of tax exceeds the GBP 2.05 left on the placement.',
            $rejection->message,
        );
    }

    #[Test]
    public function aReversalBeyondTheTaxEarlierOnesLeftIsRejectedOnThatCode(): void
    {
        $earlier = [
            self::split('txn-0', '0.00', '0.00', '0.00', '0.45'),
            self::split('txn-1', '0.00', '0.00', '0.00', '0.25'),
        ];

        $rejection = AgencyReversalPolicy::decide(self::taxedPlacement(), $earlier, self::reversal(
            'txn-2',
            '0.21',
            [self::tax('0.21')],
        ))->expectErr('the reversal exceeds what is left');

        self::assertSame(AgencyReversalRejectionReason::TaxExceedsRemaining, $rejection->reason);
        self::assertTrue($rejection->requested->isEqualTo(Money::of('0.21', 'GBP')));
        self::assertTrue($rejection->remaining->isEqualTo(Money::of('0.20', 'GBP')));
        self::assertSame(
            'A reversal relieves GBP 0.21 of tax code TAX, but the placement has GBP 0.20 of it left.',
            $rejection->message,
        );
    }

    /**
     * @param list<TaxTotal> $taxes
     */
    #[Test]
    #[DataProvider('rejectedFirstReversals')]
    public function aFirstReversalBeyondThePlacementIsRejected(
        string $amount,
        array $taxes,
        AgencyReversalRejectionReason $reason,
        string $message,
    ): void {
        $rejection = AgencyReversalPolicy::decide(
            self::taxedPlacement(),
            [],
            self::reversal('txn-1', $amount, $taxes),
        )->expectErr('the reversal exceeds what is left');

        self::assertSame($reason, $rejection->reason);
        self::assertSame($message, $rejection->message);
    }

    /**
     * @return iterable<string, array{string, list<TaxTotal>, AgencyReversalRejectionReason, string}>
     */
    public static function rejectedFirstReversals(): iterable
    {
        yield 'more than was placed' => [
            '9.21',
            [self::tax('0.90')],
            AgencyReversalRejectionReason::NetExceedsRemaining,
            'A reversal of GBP 8.31 net of tax exceeds the GBP 8.30 left on the placement.',
        ];
        yield 'too little tax, so more than was placed net of it' => [
            '9.20',
            [self::tax('0.08')],
            AgencyReversalRejectionReason::NetExceedsRemaining,
            'A reversal of GBP 9.12 net of tax exceeds the GBP 8.30 left on the placement.',
        ];
        yield 'more tax than was booked' => [
            '9.20',
            [self::tax('0.91')],
            AgencyReversalRejectionReason::TaxExceedsRemaining,
            'A reversal relieves GBP 0.91 of tax code TAX, but the placement has GBP 0.90 of it left.',
        ];
        yield 'a code that was never booked' => [
            '0.91',
            [self::tax('0.90'), new TaxTotal('OTHER', Money::of('0.01', 'GBP'))],
            AgencyReversalRejectionReason::TaxExceedsRemaining,
            'A reversal relieves GBP 0.01 of tax code OTHER, but the placement has GBP 0.00 of it left.',
        ];
    }

    /**
     * @param list<TaxTotal> $taxes
     */
    #[Test]
    #[DataProvider('impossibleReversals')]
    public function aReversalThePlacementCannotAccountForThrows(
        TransactionType $type,
        string $amount,
        string $currency,
        array $taxes,
        string $message,
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        AgencyReversalPolicy::decide(
            self::taxedPlacement(),
            [],
            new Transaction(
                TransactionId::fromString('txn-1'),
                $type,
                Money::of($amount, $currency),
                new ExternalRef(Provider::fromString('stripe'), 'ref', 'ext-1'),
                new Provenance(ProvenanceType::Refund, 'customer-1'),
                Instant::of(1_750_000_100),
                $taxes,
            ),
        );
    }

    /**
     * @return iterable<string, array{TransactionType, string, string, list<TaxTotal>, string}>
     */
    public static function impossibleReversals(): iterable
    {
        yield 'a type that reverses no supply' => [
            new AdditionalCharge(),
            '9.20',
            'GBP',
            [],
            'A additional_charge transaction reverses no supply, so it cannot reverse a placement.',
        ];
        yield 'another currency' => [
            new CreditNote(),
            '9.20',
            'EUR',
            [new TaxTotal('TAX', Money::of('0.90', 'EUR'))],
            'A reversal must be in the currency of the placement it reverses.',
        ];
        yield 'a taxed placement reversed without its tax' => [
            new CreditNote(),
            '9.20',
            'GBP',
            [],
            'A reversal of a taxed placement must carry its tax breakdown.',
        ];
        yield 'tax the reversal still owes' => [
            new CreditNote(),
            '9.20',
            'GBP',
            [new TaxTotal('TAX', Money::of('-0.01', 'GBP'))],
            'A reversal cannot owe tax code TAX back to a placement; GBP -0.01 is negative.',
        ];
    }

    #[Test]
    public function aRedeliveryCarryingTheSameAmountsIsAccepted(): void
    {
        $this->expectNotToPerformAssertions();

        AgencyReversalPolicy::assertRedelivery(
            self::split('txn-1', '3.30', '0.00', '0.85', '0.45'),
            self::reversal('txn-1', '4.60', [self::tax('0.45'), new TaxTotal('ZERO', Money::zero('GBP'))]),
        );
    }

    /**
     * @param list<TaxTotal> $taxes
     */
    #[Test]
    #[DataProvider('differingRedeliveries')]
    public function aDifferentTransactionUnderAReversedIdThrows(string $amount, array $taxes): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Transaction txn-1 was already reversed with different amounts; one id names two facts.',
        );

        AgencyReversalPolicy::assertRedelivery(
            self::split('txn-1', '3.30', '0.00', '0.85', '0.45'),
            self::reversal('txn-1', $amount, $taxes),
        );
    }

    /**
     * @return iterable<string, array{string, list<TaxTotal>}>
     */
    public static function differingRedeliveries(): iterable
    {
        yield 'another net' => ['4.61', [self::tax('0.45')]];
        yield 'the same gross split differently' => ['4.60', [self::tax('0.25')]];
        yield 'a code the split never relieved' => [
            '4.61',
            [self::tax('0.45'), new TaxTotal('OTHER', Money::of('0.01', 'GBP'))],
        ];
        yield 'a code the split relieved left out' => ['4.15', []];
    }

    #[Test]
    public function anUntaxedPlacementNeedsNoBreakdown(): void
    {
        $split = AgencyReversalPolicy::decide(self::evenly(), [], self::reversal('txn-1', '3.00'))->expect(
            'the reversal fits what is left',
        );

        self::assertSame(['1.00', '1.00', '1.00'], self::describe($split));
    }

    private static function taxedPlacement(): AgencyComponents
    {
        return new AgencyComponents(
            Provider::fromString('acme'),
            Money::of('6.60', 'GBP'),
            Money::zero('GBP'),
            Money::of('1.70', 'GBP'),
            [self::tax('0.90')],
        );
    }

    private static function evenly(): AgencyComponents
    {
        return new AgencyComponents(
            Provider::fromString('acme'),
            Money::of('1.00', 'GBP'),
            Money::of('1.00', 'GBP'),
            Money::of('1.00', 'GBP'),
        );
    }

    private static function tax(string $amount): TaxTotal
    {
        return new TaxTotal('TAX', Money::of($amount, 'GBP'));
    }

    private static function split(
        string $id,
        string $onward,
        string $fee,
        string $commission,
        ?string $tax = null,
    ): AgencyReversalSplit {
        return new AgencyReversalSplit(
            TransactionId::fromString($id),
            Provider::fromString('acme'),
            Money::of($onward, 'GBP'),
            Money::of($fee, 'GBP'),
            Money::of($commission, 'GBP'),
            $tax === null ? [] : [self::tax($tax)],
        );
    }

    /**
     * @param list<TaxTotal> $taxes
     */
    private static function reversal(string $id, string $amount, array $taxes = []): Transaction
    {
        return new Transaction(
            TransactionId::fromString($id),
            new CreditNote(),
            Money::of($amount, 'GBP'),
            new ExternalRef(Provider::fromString('stripe'), 'ref', 'ext-' . $id),
            new Provenance(ProvenanceType::Refund, 'customer-1'),
            Instant::of(1_750_000_100),
            $taxes,
        );
    }

    /**
     * The onward share, fee and commission, then each code's tax.
     *
     * @return list<string>
     */
    private static function describe(AgencyReversalSplit $split): array
    {
        $described = [
            (string) $split->owedOnward->getAmount(),
            (string) $split->fee->getAmount(),
            (string) $split->commission->getAmount(),
        ];

        foreach ($split->taxes as $tax) {
            $described[] = $tax->code . ' ' . $tax->amount->getAmount();
        }

        return $described;
    }
}
