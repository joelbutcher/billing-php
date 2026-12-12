<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\Settlement;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\ExplicitlyMappedClassNameInflector;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\Serialization\ConstructingMessageSerializer;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Charge;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Fee;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\FeeReversal;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Payout;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\PayoutReversal;
use JoelButcher\Billing\Contracts\Settlement\SettlementDiscrepancy;
use JoelButcher\Billing\Contracts\Settlement\SettlementLine;
use JoelButcher\Billing\Contracts\Settlement\SettlementLineType;
use JoelButcher\Billing\Contracts\Settlement\SettlementReport;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Settlement\Event\SettlementDiscrepancyDetected;
use JoelButcher\Billing\Core\Settlement\Event\SettlementFeeRecorded;
use JoelButcher\Billing\Core\Settlement\Event\SettlementLineMatched;
use JoelButcher\Billing\Core\Settlement\Event\SettlementPayoutRecorded;
use JoelButcher\Billing\Core\Settlement\Event\SettlementReportIngested;
use JoelButcher\Billing\Core\Settlement\SettlementEventNames;
use JoelButcher\Billing\Core\Shared\EventNames;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class SettlementEventSerializationTest extends TestCase
{
    private function serializer(): ConstructingMessageSerializer
    {
        return new ConstructingMessageSerializer(new ExplicitlyMappedClassNameInflector(EventNames::merge(
            SettlementEventNames::MAP,
        )));
    }

    private function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }

    private function line(): SettlementLine
    {
        return new SettlementLine(
            SettlementLineType::Charge,
            new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1'),
            $this->gbp('100.00'),
            $this->gbp('3.00'),
        );
    }

    /**
     * @param non-empty-string $expectedName
     */
    private function roundTrip(object $event, string $expectedName): object
    {
        /** @var array{headers: array<string, mixed>, payload: array<string, mixed>} $serialized */
        $serialized = $this->serializer()->serializeMessage(new Message($event));

        self::assertSame($expectedName, $serialized['headers'][Header::EVENT_TYPE] ?? null);

        return $this->serializer()->unserializePayload($serialized)->payload();
    }

    #[Test]
    public function anIngestedFactSerializesUnderItsStableNameAndRoundTrips(): void
    {
        $event = new SettlementReportIngested(
            new SettlementReport(
                Provider::fromString('stripe'),
                new ExternalRef(Provider::fromString('stripe'), 'payout', 'po_1'),
                $this->gbp('97.00'),
                Instant::of(1_750_000_000),
                $this->line(),
            ),
        );

        $roundTripped = $this->roundTrip($event, 'billing.settlement.report_ingested');

        self::assertInstanceOf(SettlementReportIngested::class, $roundTripped);
        self::assertTrue($roundTripped->report->declaredPayout->isEqualTo($this->gbp('97.00')));
        self::assertCount(1, $roundTripped->report->lines);
    }

    #[Test]
    public function aMatchedFactSerializesUnderItsStableNameAndRoundTrips(): void
    {
        $roundTripped = $this->roundTrip(new SettlementLineMatched($this->line()), 'billing.settlement.line_matched');

        self::assertInstanceOf(SettlementLineMatched::class, $roundTripped);
        self::assertTrue($roundTripped->line->equals($this->line()));
    }

    #[Test]
    public function aFeeFactSerializesUnderItsStableNameAndRoundTrips(): void
    {
        $event = new SettlementFeeRecorded(
            new Transaction(
                TransactionId::fromString('txn-1'),
                new Fee(),
                $this->gbp('3.00'),
                new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1'),
                new Provenance(ProvenanceType::Settlement, 'settle-1'),
                Instant::of(1_750_000_000),
            ),
        );

        $roundTripped = $this->roundTrip($event, 'billing.settlement.fee_recorded');

        self::assertInstanceOf(SettlementFeeRecorded::class, $roundTripped);
        self::assertTrue($roundTripped->transaction->equals($event->transaction));
        self::assertTrue($roundTripped->transaction->money->isEqualTo($this->gbp('3.00')));
    }

    #[Test]
    public function aPayoutFactSerializesUnderItsStableNameAndRoundTrips(): void
    {
        $event = new SettlementPayoutRecorded(
            new Transaction(
                TransactionId::fromString('txn-2'),
                new Payout(),
                $this->gbp('97.00'),
                new ExternalRef(Provider::fromString('stripe'), 'payout', 'po_1'),
                new Provenance(ProvenanceType::Settlement, 'settle-1'),
                Instant::of(1_750_000_000),
            ),
        );

        $roundTripped = $this->roundTrip($event, 'billing.settlement.payout_recorded');

        self::assertInstanceOf(SettlementPayoutRecorded::class, $roundTripped);
        self::assertTrue($roundTripped->transaction->equals($event->transaction));
        self::assertTrue($roundTripped->transaction->money->isEqualTo($this->gbp('97.00')));
    }

    /**
     * A returned fee and a reversed payout ride the same event names as their
     * forward types: the transaction's stored `type` is what says which way the
     * money moved, so that is what is pinned here.
     *
     * @return iterable<string, array{object, non-empty-string, non-empty-string, class-string}>
     */
    public static function reversedMovements(): iterable
    {
        $transaction = static fn(
            string $id,
            TransactionType $type,
            string $amount,
            ExternalRef $ref,
        ): Transaction => new Transaction(
            TransactionId::fromString($id),
            $type,
            Money::of($amount, 'GBP'),
            $ref,
            new Provenance(ProvenanceType::Settlement, 'settle-1'),
            Instant::of(1_750_000_000),
        );

        yield 'a returned fee' => [
            new SettlementFeeRecorded($transaction(
                'txn-1',
                new FeeReversal(),
                '1.50',
                new ExternalRef(Provider::fromString('stripe'), 'refund', 're_1'),
            )),
            'billing.settlement.fee_recorded',
            'fee_reversal',
            FeeReversal::class,
        ];
        yield 'a reversed payout' => [
            new SettlementPayoutRecorded($transaction(
                'txn-2',
                new PayoutReversal(),
                '48.50',
                new ExternalRef(Provider::fromString('stripe'), 'payout', 'po_5'),
            )),
            'billing.settlement.payout_recorded',
            'payout_reversal',
            PayoutReversal::class,
        ];
    }

    /**
     * @param non-empty-string $eventName
     * @param non-empty-string $wireName
     * @param class-string $type
     */
    #[Test]
    #[DataProvider('reversedMovements')]
    public function aReversedMovementSerializesUnderItsForwardEventNameAndRoundTripsItsType(
        SettlementFeeRecorded|SettlementPayoutRecorded $event,
        string $eventName,
        string $wireName,
        string $type,
    ): void {
        /** @var array{headers: array<string, mixed>, payload: array<string, mixed>} $serialized */
        $serialized = $this->serializer()->serializeMessage(new Message($event));

        self::assertSame($eventName, $serialized['headers'][Header::EVENT_TYPE] ?? null);
        self::assertSame($wireName, $serialized['payload']['type'] ?? null);

        $roundTripped = $this->serializer()->unserializePayload($serialized)->payload();

        self::assertInstanceOf($event::class, $roundTripped);
        self::assertInstanceOf($type, $roundTripped->transaction->type);
        self::assertTrue($roundTripped->transaction->money->isEqualTo($event->transaction->money));
    }

    #[Test]
    public function anAmountMismatchDiscrepancyFactRoundTripsWithItsLedgerTransaction(): void
    {
        $discrepancy = SettlementDiscrepancy::amountMismatch(
            new SettlementLine(
                SettlementLineType::Charge,
                new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1'),
                $this->gbp('99.99'),
                $this->gbp('3.00'),
            ),
            new Transaction(
                TransactionId::fromString('txn-3'),
                new Charge(),
                $this->gbp('100.00'),
                new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1'),
                new Provenance(ProvenanceType::Payment, 'pay-1'),
                Instant::of(1_750_000_000),
            ),
        );

        $roundTripped = $this->roundTrip(
            new SettlementDiscrepancyDetected($discrepancy),
            'billing.settlement.discrepancy_detected',
        );

        self::assertInstanceOf(SettlementDiscrepancyDetected::class, $roundTripped);
        self::assertTrue($roundTripped->discrepancy->equals($discrepancy));
        self::assertTrue(
            $roundTripped
                ->discrepancy
                ->transaction
                ->isSomeAnd(fn(Transaction $transaction): bool => $transaction->money->isEqualTo($this->gbp('100.00'))),
        );
    }

    #[Test]
    public function aDiscrepancyFactSerializesUnderItsStableNameAndRoundTrips(): void
    {
        $discrepancy = SettlementDiscrepancy::payoutMismatch($this->gbp('90.00'), $this->gbp('97.00'));

        $roundTripped = $this->roundTrip(
            new SettlementDiscrepancyDetected($discrepancy),
            'billing.settlement.discrepancy_detected',
        );

        self::assertInstanceOf(SettlementDiscrepancyDetected::class, $roundTripped);
        self::assertTrue($roundTripped->discrepancy->equals($discrepancy));
    }
}
