<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Settlement;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use InvalidArgumentException;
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
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(SettlementReportIngested::class)]
#[CoversClass(SettlementLineMatched::class)]
#[CoversClass(SettlementFeeRecorded::class)]
#[CoversClass(SettlementPayoutRecorded::class)]
#[CoversClass(SettlementDiscrepancyDetected::class)]
final class SettlementEventsTest extends TestCase
{
    private function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }

    private function charge(string $id = 'ch_1'): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), 'charge', $id);
    }

    private function payoutRef(): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), 'payout', 'po_1');
    }

    private function line(): SettlementLine
    {
        return new SettlementLine(
            SettlementLineType::Charge,
            $this->charge(),
            $this->gbp('100.00'),
            $this->gbp('3.00'),
        );
    }

    private function report(): SettlementReport
    {
        return new SettlementReport(
            Provider::fromString('stripe'),
            $this->payoutRef(),
            $this->gbp('97.00'),
            Instant::of(1_750_000_000),
            $this->line(),
        );
    }

    private function transaction(
        TransactionType $type,
        string $amount,
        ProvenanceType $provenance = ProvenanceType::Settlement,
    ): Transaction {
        return new Transaction(
            TransactionId::fromString('txn-1'),
            $type,
            $this->gbp($amount),
            $type instanceof Payout || $type instanceof PayoutReversal ? $this->payoutRef() : $this->charge(),
            new Provenance($provenance, 'settle-1'),
            Instant::of(1_750_000_000),
        );
    }

    #[Test]
    public function anIngestedFactCarriesTheReportAndRoundTrips(): void
    {
        $event = new SettlementReportIngested($this->report());

        self::assertTrue($event->report->payout->equals($this->payoutRef()));

        $restored = SettlementReportIngested::fromPayload($event->toPayload());

        self::assertTrue($restored->report->declaredPayout->isEqualTo($this->gbp('97.00')));
        self::assertTrue($restored->report->settledAt->isEqualTo(Instant::of(1_750_000_000)));
        self::assertCount(1, $restored->report->lines);
        self::assertTrue($restored->report->lines->at(0)->equals($this->line()));
    }

    #[Test]
    public function aMatchedFactCarriesTheLineAndRoundTrips(): void
    {
        $event = new SettlementLineMatched($this->line());

        self::assertTrue($event->line->equals($this->line()));

        $restored = SettlementLineMatched::fromPayload($event->toPayload());

        self::assertTrue($restored->line->equals($this->line()));
    }

    #[Test]
    public function aFeeFactCarriesItsTransactionAndRoundTrips(): void
    {
        $event = new SettlementFeeRecorded($this->transaction(new Fee(), '3.00'));

        self::assertInstanceOf(Fee::class, $event->transaction->type);

        $restored = SettlementFeeRecorded::fromPayload($event->toPayload());

        self::assertTrue($restored->transaction->equals($event->transaction));
        self::assertTrue($restored->transaction->money->isEqualTo($this->gbp('3.00')));
        self::assertSame(ProvenanceType::Settlement, $restored->transaction->provenance->type);
    }

    #[Test]
    public function aFeeFactRejectsANonFeeTransaction(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A settlement fee event must carry a fee or fee reversal transaction.');

        new SettlementFeeRecorded($this->transaction(new Charge(), '3.00'));
    }

    #[Test]
    public function aFeeFactCarriesAFeeTheGatewayHandedBackAndRoundTrips(): void
    {
        $event = new SettlementFeeRecorded($this->transaction(new FeeReversal(), '1.50'));

        $restored = SettlementFeeRecorded::fromPayload($event->toPayload());

        self::assertInstanceOf(FeeReversal::class, $restored->transaction->type);
        self::assertTrue($restored->transaction->equals($event->transaction));
        self::assertTrue($restored->transaction->money->isEqualTo($this->gbp('1.50')));
    }

    #[Test]
    public function aFeeFactRejectsAReversedPayout(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A settlement fee event must carry a fee or fee reversal transaction.');

        new SettlementFeeRecorded($this->transaction(new PayoutReversal(), '1.50'));
    }

    #[Test]
    public function aFeeFactRejectsNonSettlementProvenance(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A settlement fee event must carry settlement provenance.');

        new SettlementFeeRecorded($this->transaction(new Fee(), '3.00', ProvenanceType::Payment));
    }

    #[Test]
    public function aPayoutFactCarriesItsTransactionAndRoundTrips(): void
    {
        $event = new SettlementPayoutRecorded($this->transaction(new Payout(), '97.00'));

        self::assertInstanceOf(Payout::class, $event->transaction->type);

        $restored = SettlementPayoutRecorded::fromPayload($event->toPayload());

        self::assertTrue($restored->transaction->equals($event->transaction));
        self::assertTrue($restored->transaction->money->isEqualTo($this->gbp('97.00')));
        self::assertTrue($restored->transaction->externalRef->equals($this->payoutRef()));
    }

    #[Test]
    public function aPayoutFactRejectsANonPayoutTransaction(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A settlement payout event must carry a payout or payout reversal transaction.');

        new SettlementPayoutRecorded($this->transaction(new Fee(), '97.00'));
    }

    #[Test]
    public function aPayoutFactCarriesAPayoutTheGatewayPulledBackAndRoundTrips(): void
    {
        $event = new SettlementPayoutRecorded($this->transaction(new PayoutReversal(), '48.50'));

        $restored = SettlementPayoutRecorded::fromPayload($event->toPayload());

        self::assertInstanceOf(PayoutReversal::class, $restored->transaction->type);
        self::assertTrue($restored->transaction->equals($event->transaction));
        self::assertTrue($restored->transaction->money->isEqualTo($this->gbp('48.50')));
        self::assertTrue($restored->transaction->externalRef->equals($this->payoutRef()));
    }

    #[Test]
    public function aPayoutFactRejectsAReturnedFee(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A settlement payout event must carry a payout or payout reversal transaction.');

        new SettlementPayoutRecorded($this->transaction(new FeeReversal(), '48.50'));
    }

    #[Test]
    public function aPayoutFactRejectsNonSettlementProvenance(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A settlement payout event must carry settlement provenance.');

        new SettlementPayoutRecorded($this->transaction(new Payout(), '97.00', ProvenanceType::Refund));
    }

    #[Test]
    public function anUnmatchedLineDiscrepancyFactRoundTrips(): void
    {
        $discrepancy = SettlementDiscrepancy::unmatchedLine($this->line());
        $event = new SettlementDiscrepancyDetected($discrepancy);

        self::assertTrue($event->discrepancy->equals($discrepancy));

        $restored = SettlementDiscrepancyDetected::fromPayload($event->toPayload());

        self::assertTrue($restored->discrepancy->equals($discrepancy));
    }

    #[Test]
    public function aPayoutMismatchDiscrepancyFactRoundTrips(): void
    {
        $discrepancy = SettlementDiscrepancy::payoutMismatch($this->gbp('90.00'), $this->gbp('97.00'));

        $restored = SettlementDiscrepancyDetected::fromPayload(
            new SettlementDiscrepancyDetected($discrepancy)->toPayload(),
        );

        self::assertTrue($restored->discrepancy->equals($discrepancy));
    }
}
