<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Financing;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Financing\LenderStatementFacts;
use JoelButcher\Billing\Contracts\Financing\LenderStatementId;
use JoelButcher\Billing\Contracts\Financing\LenderStatementLine;
use JoelButcher\Billing\Contracts\Financing\LenderStatementReport;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderAdvance;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Financing\Command\IngestLenderStatement;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(IngestLenderStatement::class)]
final class LenderStatementCommandsTest extends TestCase
{
    #[Test]
    public function ingestCarriesTheStatementIdReportNetTransactionIdAndKnownTransactions(): void
    {
        $lender = Provider::fromString('acme_lender');
        $report = new LenderStatementReport(
            $lender,
            'STMT-1',
            Money::of('900.00', 'GBP'),
            Instant::of(1_750_000_000),
            new LenderStatementLine(new ExternalRef($lender, 'advance', 'ADV-1'), Money::of('900.00', 'GBP')),
        );
        $known = new Transaction(
            TransactionId::fromString('txn-1'),
            new LenderAdvance(),
            Money::of('900.00', 'GBP'),
            new ExternalRef($lender, 'advance', 'ADV-1'),
            new Provenance(ProvenanceType::Manual, 'advance-1'),
            Instant::of(1_750_000_000),
        );
        $facts = LenderStatementFacts::of($known);

        $command = new IngestLenderStatement(
            LenderStatementId::fromString('stmt-1'),
            $report,
            TransactionId::fromString('txn-net-1'),
            $facts,
        );

        self::assertTrue($command->statementId->equals(LenderStatementId::fromString('stmt-1')));
        self::assertSame($report, $command->report);
        self::assertTrue($command->netTransactionId->equals(TransactionId::fromString('txn-net-1')));
        self::assertSame($facts, $command->facts);
    }
}
