<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\Settlement;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\UnsupportedTransactionType;
use JoelButcher\Billing\Contracts\Settlement\ReconciliationFacts;
use JoelButcher\Billing\Contracts\Settlement\SettlementDiscrepancyKind;
use JoelButcher\Billing\Contracts\Settlement\SettlementId;
use JoelButcher\Billing\Contracts\Settlement\SettlementLine;
use JoelButcher\Billing\Contracts\Settlement\SettlementLineType;
use JoelButcher\Billing\Contracts\Settlement\SettlementReport;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\TransactionTypeNames;
use JoelButcher\Billing\Core\Settlement\Event\SettlementDiscrepancyDetected;
use JoelButcher\Billing\Core\Settlement\SettlementReconciliation;
use JoelButcher\Billing\Core\Settlement\SettlementReconciliationResult;
use JoelButcher\Billing\Testing\InMemory\SequentialIdGenerator;
use JoelButcher\Billing\Tests\Contract\Ledger\Fixtures\LenderIncentive;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * A transaction of a type you registered yourself settles like a shipped one: a report line
 * with its external reference settles it, and a discrepancy that carries it reads back from
 * storage as long as the type is registered before Settlement replays.
 */
#[CoversNothing]
final class ConsumerTransactionTypeSettlementTest extends TestCase
{
    private const int SETTLED_AT = 1_750_000_000;

    #[\Override]
    protected function tearDown(): void
    {
        new ReflectionProperty(TransactionTypeNames::class, 'default')->setValue(null, null);
    }

    #[Test]
    public function aReportLineWithItsReferenceSettlesARegisteredTypeOfYourOwn(): void
    {
        TransactionTypeNames::register(new LenderIncentive());
        $incentive = self::incentive('inc_1');

        $result = self::reconcile(self::report(self::line('inc_1')), $incentive);

        self::assertCount(1, $result->matched);
        self::assertTrue($result->matched[0]->reference->equals($incentive->externalRef));
        self::assertSame([], $result->discrepancies);
    }

    #[Test]
    public function anUnsettledTypeOfYourOwnIsRaisedAndReadsBackWhileItIsRegistered(): void
    {
        TransactionTypeNames::register(new LenderIncentive());
        $settled = self::incentive('inc_1');
        $outstanding = self::incentive('inc_2');

        $result = self::reconcile(self::report(self::line('inc_1')), $settled, $outstanding);

        self::assertCount(1, $result->discrepancies);
        $discrepancy = $result->discrepancies[0];
        self::assertSame(SettlementDiscrepancyKind::UnsettledTransaction, $discrepancy->kind);

        $stored = new SettlementDiscrepancyDetected($discrepancy)->toPayload();
        $replayed = SettlementDiscrepancyDetected::fromPayload($stored)->discrepancy;

        self::assertTrue($replayed->equals($discrepancy));
        self::assertInstanceOf(
            LenderIncentive::class,
            $replayed->transaction->expect('an unsettled-transaction discrepancy carries it')->type,
        );

        new ReflectionProperty(TransactionTypeNames::class, 'default')->setValue(null, null);

        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage('No transaction type is registered under the wire name "x_lender_incentive".');

        SettlementDiscrepancyDetected::fromPayload($stored);
    }

    private static function incentive(string $id): Transaction
    {
        return new Transaction(
            TransactionId::fromString('txn-' . $id),
            new LenderIncentive(),
            Money::of('150.00', 'GBP'),
            new ExternalRef(Provider::fromString('acme_lender'), 'incentive', $id),
            new Provenance(ProvenanceType::Manual, $id),
            Instant::of(self::SETTLED_AT),
        );
    }

    private static function line(string $id): SettlementLine
    {
        return new SettlementLine(
            SettlementLineType::Charge,
            new ExternalRef(Provider::fromString('acme_lender'), 'incentive', $id),
            Money::of('150.00', 'GBP'),
            Money::of('0.00', 'GBP'),
        );
    }

    private static function report(SettlementLine ...$lines): SettlementReport
    {
        return new SettlementReport(
            Provider::fromString('acme_lender'),
            new ExternalRef(Provider::fromString('acme_lender'), 'payout', 'po_1'),
            Money::of('150.00', 'GBP'),
            Instant::of(self::SETTLED_AT),
            ...$lines,
        );
    }

    private static function reconcile(SettlementReport $report, Transaction ...$known): SettlementReconciliationResult
    {
        return SettlementReconciliation::reconcile(
            SettlementId::fromString('settle-1'),
            $report,
            new SequentialIdGenerator(),
            ReconciliationFacts::of(...$known)->outstanding(...$known),
        );
    }
}
