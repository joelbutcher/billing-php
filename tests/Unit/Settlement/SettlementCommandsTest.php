<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Settlement;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Charge;
use JoelButcher\Billing\Contracts\Settlement\ReconciliationFacts;
use JoelButcher\Billing\Contracts\Settlement\SettlementId;
use JoelButcher\Billing\Contracts\Settlement\SettlementLine;
use JoelButcher\Billing\Contracts\Settlement\SettlementLineType;
use JoelButcher\Billing\Contracts\Settlement\SettlementReport;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Settlement\Command\IngestSettlementReport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(IngestSettlementReport::class)]
final class SettlementCommandsTest extends TestCase
{
    #[Test]
    public function ingestCarriesTheSettlementIdReportAndKnownTransactions(): void
    {
        $report = new SettlementReport(
            Provider::fromString('stripe'),
            new ExternalRef(Provider::fromString('stripe'), 'payout', 'po_1'),
            Money::of('97.00', 'GBP'),
            Instant::of(1_750_000_000),
            new SettlementLine(
                SettlementLineType::Charge,
                new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1'),
                Money::of('100.00', 'GBP'),
                Money::of('3.00', 'GBP'),
            ),
        );
        $known = new Transaction(
            TransactionId::fromString('txn-1'),
            new Charge(),
            Money::of('100.00', 'GBP'),
            new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1'),
            new Provenance(ProvenanceType::Payment, 'pay-1'),
            Instant::of(1_750_000_000),
        );

        $command = new IngestSettlementReport(
            SettlementId::fromString('settle-1'),
            $report,
            ReconciliationFacts::of($known),
        );

        self::assertTrue($command->settlementId->equals(SettlementId::fromString('settle-1')));
        self::assertSame($report, $command->report);
        self::assertCount(1, $command->facts->known);
        self::assertTrue($command->facts->known[0]->equals($known));
    }

    #[Test]
    public function ingestMayCarryNoKnownTransactions(): void
    {
        $report = new SettlementReport(
            Provider::fromString('stripe'),
            new ExternalRef(Provider::fromString('stripe'), 'payout', 'po_2'),
            Money::of('50.00', 'GBP'),
            Instant::of(1_750_000_000),
            new SettlementLine(
                SettlementLineType::Charge,
                new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_unknown'),
                Money::of('50.00', 'GBP'),
                Money::of('0.00', 'GBP'),
            ),
        );

        $command = new IngestSettlementReport(SettlementId::fromString('settle-2'), $report, ReconciliationFacts::of());

        self::assertSame([], $command->facts->known);
    }
}
