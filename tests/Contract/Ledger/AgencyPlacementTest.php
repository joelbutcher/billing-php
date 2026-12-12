<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\ExplicitlyMappedClassNameInflector;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\Serialization\ConstructingMessageSerializer;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\AgencyPlacementId;
use JoelButcher\Billing\Contracts\Ledger\AgencyReversalRejectionReason;
use JoelButcher\Billing\Contracts\Ledger\AgencyReversalSplit;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\TaxSettlement;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\AdditionalCharge;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\CreditNote;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\AgencyComponents;
use JoelButcher\Billing\Core\Ledger\Events\AgencyPlacementBooked;
use JoelButcher\Billing\Core\Ledger\Events\AgencyPlacementReversed;
use JoelButcher\Billing\Core\Ledger\LedgerEventNames;
use JoelButcher\Billing\Core\Shared\EventNames;
use JoelButcher\Billing\Infra\Ledger\AgencyPlacement;
use JoelButcher\Billing\Testing\Scenario\AggregateScenario;
use LogicException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class AgencyPlacementTest extends TestCase
{
    /**
     * @return AggregateScenario<AgencyPlacement>
     */
    private static function scenario(): AggregateScenario
    {
        return AggregateScenario::for(AgencyPlacement::class, AgencyPlacementId::fromString('order-1'));
    }

    private static function placed(): AgencyComponents
    {
        return new AgencyComponents(
            Provider::fromString('acme'),
            Money::of('6.60', 'GBP'),
            Money::zero('GBP'),
            Money::of('1.70', 'GBP'),
            [new TaxTotal('TAX', Money::of('0.90', 'GBP'))],
        );
    }

    private static function booked(): AgencyPlacementBooked
    {
        return new AgencyPlacementBooked(self::placed(), Instant::of(1_750_000_000));
    }

    private static function reversal(string $id, string $amount, string $tax): Transaction
    {
        return new Transaction(
            TransactionId::fromString($id),
            new CreditNote(),
            Money::of($amount, 'GBP'),
            new ExternalRef(Provider::fromString('stripe'), 'balance', 'bal-1'),
            new Provenance(ProvenanceType::CustomerBalance, 'cbal-1'),
            Instant::of(1_750_000_100),
            [new TaxTotal('TAX', Money::of($tax, 'GBP'))],
        );
    }

    private static function split(string $id, string $onward, string $commission, string $tax): AgencyReversalSplit
    {
        return new AgencyReversalSplit(
            TransactionId::fromString($id),
            Provider::fromString('acme'),
            Money::of($onward, 'GBP'),
            Money::zero('GBP'),
            Money::of($commission, 'GBP'),
            [new TaxTotal('TAX', Money::of($tax, 'GBP'))],
        );
    }

    #[Test]
    public function bookingRecordsThePlacedComponents(): void
    {
        self::scenario()
            ->whenCreating(static fn() => AgencyPlacement::book(
                AgencyPlacementId::fromString('order-1'),
                self::placed(),
                Instant::of(1_750_000_000),
            ))
            ->then(self::booked());
    }

    #[Test]
    public function aReversalRelievesTaxFromTheAccountThePlacementBookedItTo(): void
    {
        $placed = self::placed();
        $routed = new AgencyComponents(
            $placed->principal,
            $placed->owedOnward,
            $placed->fee,
            $placed->commission,
            $placed->taxes,
            ['TAX' => TaxSettlement::Principal],
        );
        $split = new AgencyReversalSplit(
            TransactionId::fromString('txn-1'),
            Provider::fromString('acme'),
            Money::of('3.30', 'GBP'),
            Money::zero('GBP'),
            Money::of('0.85', 'GBP'),
            [new TaxTotal('TAX', Money::of('0.45', 'GBP'))],
            ['TAX' => TaxSettlement::Principal],
        );

        self::scenario()
            ->given(new AgencyPlacementBooked($routed, Instant::of(1_750_000_000)))
            ->when(static function (AgencyPlacement $placement) use ($split): void {
                $outcome = $placement
                    ->reverse(self::reversal('txn-1', '4.60', '0.45'))
                    ->expect('the reversal fits what is left');

                self::assertEquals($split, $outcome->split);
            })
            ->then(new AgencyPlacementReversed($split));
    }

    #[Test]
    public function aReversalRecordsTheSplitItDecidedAndReturnsIt(): void
    {
        self::scenario()
            ->given(self::booked())
            ->when(static function (AgencyPlacement $placement): void {
                $outcome = $placement
                    ->reverse(self::reversal('txn-1', '4.60', '0.45'))
                    ->expect('the reversal fits what is left');

                self::assertFalse($outcome->isRedelivery());
                self::assertEquals(self::split('txn-1', '3.30', '0.85', '0.45'), $outcome->split);
            })
            ->then(new AgencyPlacementReversed(self::split('txn-1', '3.30', '0.85', '0.45')));
    }

    #[Test]
    public function aSecondReversalIsDecidedAgainstWhatTheFirstLeft(): void
    {
        self::scenario()
            ->given(self::booked(), new AgencyPlacementReversed(self::split('txn-1', '3.30', '0.85', '0.45')))
            ->when(static fn(AgencyPlacement $placement) => $placement->reverse(self::reversal(
                'txn-2',
                '4.60',
                '0.45',
            )))
            ->then(new AgencyPlacementReversed(self::split('txn-2', '3.30', '0.85', '0.45')));
    }

    #[Test]
    public function aReversalBeyondWhatIsLeftIsRejectedAndRecordsNothing(): void
    {
        self::scenario()
            ->given(self::booked(), new AgencyPlacementReversed(self::split('txn-1', '6.60', '1.70', '0.90')))
            ->when(static function (AgencyPlacement $placement): void {
                $rejection = $placement
                    ->reverse(self::reversal('txn-2', '9.20', '0.90'))
                    ->expectErr('the reversal exceeds what is left');

                self::assertSame(AgencyReversalRejectionReason::NetExceedsRemaining, $rejection->reason);
            })
            ->thenNothingHappened();
    }

    #[Test]
    public function aRedeliveredReversalRecordsNothingAndReturnsTheFirstSplit(): void
    {
        self::scenario()
            ->given(self::booked(), new AgencyPlacementReversed(self::split('txn-1', '6.60', '1.70', '0.90')))
            ->when(static function (AgencyPlacement $placement): void {
                $outcome = $placement
                    ->reverse(self::reversal('txn-1', '9.20', '0.90'))
                    ->expect('the reversal fits what is left');

                self::assertTrue($outcome->isRedelivery());
                self::assertEquals(self::split('txn-1', '6.60', '1.70', '0.90'), $outcome->split);
            })
            ->thenNothingHappened();
    }

    #[Test]
    public function aDifferentTransactionUnderAReversedIdThrowsAndRecordsNothing(): void
    {
        self::scenario()
            ->given(self::booked(), new AgencyPlacementReversed(self::split('txn-1', '3.30', '0.85', '0.45')))
            ->when(static fn(AgencyPlacement $placement) => $placement->reverse(self::reversal(
                'txn-1',
                '4.60',
                '0.25',
            )))
            ->thenFailsWith(InvalidArgumentException::class, 'one id names two facts');
    }

    #[Test]
    public function aPlacementThatWasNeverBookedCannotBeReversed(): void
    {
        self::scenario()
            ->when(static fn(AgencyPlacement $placement) => $placement->reverse(self::reversal(
                'txn-1',
                '9.20',
                '0.90',
            )))
            ->thenFailsWith(LogicException::class, 'Agency placement order-1 was never booked');
    }

    #[Test]
    public function aReversalThePlacementCannotAccountForThrowsAndRecordsNothing(): void
    {
        self::scenario()
            ->given(self::booked())
            ->when(static fn(AgencyPlacement $placement) => $placement->reverse(
                new Transaction(
                    TransactionId::fromString('txn-1'),
                    new AdditionalCharge(),
                    Money::of('9.20', 'GBP'),
                    new ExternalRef(Provider::fromString('stripe'), 'ref', 'ref-1'),
                    new Provenance(ProvenanceType::Refund, 'customer-1'),
                    Instant::of(1_750_000_100),
                ),
            ))
            ->thenFailsWith(InvalidArgumentException::class, 'reverses no supply');
    }

    /**
     * @return iterable<string, array{object, non-empty-string}>
     */
    public static function placementEvents(): iterable
    {
        yield 'booked' => [self::booked(), 'billing.agency_placement.booked'];
        yield 'reversed' => [
            new AgencyPlacementReversed(self::split('txn-1', '3.30', '0.85', '0.45')),
            'billing.agency_placement.reversed',
        ];
    }

    /**
     * @param non-empty-string $expectedName
     */
    #[Test]
    #[DataProvider('placementEvents')]
    public function placementEventsSerializeUnderTheirStableNamesAndRoundTrip(object $event, string $expectedName): void
    {
        $serializer = new ConstructingMessageSerializer(new ExplicitlyMappedClassNameInflector(EventNames::merge(
            LedgerEventNames::MAP,
        )));

        /** @var array{headers: array<string, mixed>, payload: array<string, mixed>} $serialized */
        $serialized = $serializer->serializeMessage(new Message($event));

        self::assertSame($expectedName, $serialized['headers'][Header::EVENT_TYPE] ?? null);
        self::assertEquals($event, $serializer->unserializePayload($serialized)->payload());
    }
}
