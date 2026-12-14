<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Financing;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Financing\LenderStatementDiscrepancy;
use JoelButcher\Billing\Contracts\Financing\LenderStatementLine;
use JoelButcher\Billing\Contracts\Financing\LenderStatementReport;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Charge;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderPayment;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderSettlement;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Financing\Event\LenderStatementDiscrepancyDetected;
use JoelButcher\Billing\Core\Financing\Event\LenderStatementIngested;
use JoelButcher\Billing\Core\Financing\Event\LenderStatementLineMatched;
use JoelButcher\Billing\Core\Financing\Event\LenderStatementNetRecorded;
use JoelButcher\Billing\Core\Financing\Event\LenderStatementNettedToZero;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(LenderStatementIngested::class)]
#[CoversClass(LenderStatementLineMatched::class)]
#[CoversClass(LenderStatementDiscrepancyDetected::class)]
#[CoversClass(LenderStatementNetRecorded::class)]
#[CoversClass(LenderStatementNettedToZero::class)]
final class LenderStatementEventsTest extends TestCase
{
    private function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }

    private function line(string $id = 'ADV-1', string $amount = '900.00'): LenderStatementLine
    {
        return new LenderStatementLine(
            new ExternalRef(Provider::fromString('acme_lender'), 'advance', $id),
            $this->gbp($amount),
        );
    }

    #[Test]
    public function anIngestedFactCarriesTheReportAndRoundTrips(): void
    {
        $report = new LenderStatementReport(
            Provider::fromString('acme_lender'),
            'STMT-1',
            $this->gbp('400.00'),
            Instant::of(1_750_000_000),
            $this->line(),
            $this->line('CLAW-1', '-500.00'),
        );
        $event = new LenderStatementIngested($report);

        self::assertSame($report, $event->report);

        $restored = LenderStatementIngested::fromPayload($event->toPayload());

        self::assertSame('STMT-1', $restored->report->reference);
        self::assertTrue($restored->report->net->isEqualTo($this->gbp('400.00')));
        self::assertTrue($restored->report->issuedAt->isEqualTo(Instant::of(1_750_000_000)));
        self::assertCount(2, $restored->report->lines);
        self::assertTrue($restored->report->lines->at(1)->equals($this->line('CLAW-1', '-500.00')));
    }

    #[Test]
    public function aMatchedFactCarriesTheLineAndRoundTrips(): void
    {
        $event = new LenderStatementLineMatched($this->line());

        self::assertTrue($event->line->equals($this->line()));

        $restored = LenderStatementLineMatched::fromPayload($event->toPayload());

        self::assertTrue($restored->line->equals($this->line()));
    }

    #[Test]
    public function aDiscrepancyFactCarriesTheDiscrepancyAndRoundTrips(): void
    {
        $discrepancy = LenderStatementDiscrepancy::amountMismatch($this->line(), $this->gbp('950.00'));
        $event = new LenderStatementDiscrepancyDetected($discrepancy);

        self::assertSame($discrepancy, $event->discrepancy);

        $restored = LenderStatementDiscrepancyDetected::fromPayload($event->toPayload());

        self::assertTrue($restored->discrepancy->equals($discrepancy));
    }

    #[Test]
    public function aNetFactCarriesTheTransactionAndRoundTripsEitherDirection(): void
    {
        $lender = Provider::fromString('acme_lender');
        $paidToUs = new Transaction(
            TransactionId::fromString('txn-net-1'),
            new LenderSettlement(),
            $this->gbp('400.00'),
            new ExternalRef($lender, 'lender_settlement', 'STMT-1'),
            new Provenance(ProvenanceType::LenderStatement, 'stmt-1'),
            Instant::of(1_750_000_000),
        );
        $paidByUs = new Transaction(
            TransactionId::fromString('txn-net-2'),
            new LenderPayment(),
            $this->gbp('100.00'),
            new ExternalRef($lender, 'lender_payment', 'STMT-2'),
            new Provenance(ProvenanceType::LenderStatement, 'stmt-2'),
            Instant::of(1_750_000_000),
        );

        foreach ([$paidToUs, $paidByUs] as $transaction) {
            $event = new LenderStatementNetRecorded($transaction);

            self::assertSame($transaction, $event->transaction);
            self::assertTrue(LenderStatementNetRecorded::fromPayload($event->toPayload())->transaction->equals(
                $transaction,
            ));
        }
    }

    private function net(
        TransactionType $type = new LenderSettlement(),
        ProvenanceType $provenance = ProvenanceType::LenderStatement,
    ): Transaction {
        return new Transaction(
            TransactionId::fromString('txn-net-1'),
            $type,
            $this->gbp('400.00'),
            new ExternalRef(Provider::fromString('acme_lender'), 'lender_settlement', 'STMT-1'),
            new Provenance($provenance, 'stmt-1'),
            Instant::of(1_750_000_000),
        );
    }

    #[Test]
    public function aNetFactRejectsATransactionThatIsNotALenderSettlementOrPayment(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'A lender statement net event must carry a lender settlement or lender payment transaction.',
        );

        new LenderStatementNetRecorded($this->net(new Charge()));
    }

    #[Test]
    public function aNetFactRejectsNonLenderStatementProvenance(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A lender statement net event must carry lender statement provenance.');

        new LenderStatementNetRecorded($this->net(new LenderSettlement(), ProvenanceType::Manual));
    }

    #[Test]
    public function aStoredNetPayloadOfAnotherTypeOrProvenanceFailsToDecode(): void
    {
        $payload = new LenderStatementNetRecorded($this->net())->toPayload();

        $this->expectException(InvalidArgumentException::class);

        LenderStatementNetRecorded::fromPayload([...$payload, 'type' => 'charge']);
    }

    #[Test]
    public function aNettedToZeroFactHasNoPayloadAndRestoresFromNone(): void
    {
        self::assertSame([], new LenderStatementNettedToZero()->toPayload());
        self::assertInstanceOf(LenderStatementNettedToZero::class, LenderStatementNettedToZero::fromPayload([]));
    }
}
