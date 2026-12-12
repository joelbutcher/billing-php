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
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Charge;
use JoelButcher\Billing\Contracts\Settlement\ReconciliationFacts;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReconciliationFacts::class)]
final class ReconciliationFactsTest extends TestCase
{
    private function ledger(string $id): Transaction
    {
        return new Transaction(
            TransactionId::fromString('txn-' . $id),
            new Charge(),
            Money::of('100.00', 'GBP'),
            new ExternalRef(Provider::fromString('stripe'), 'charge', $id),
            new Provenance(ProvenanceType::Payment, 'pay-' . $id),
            Instant::of(1_750_000_000),
        );
    }

    #[Test]
    public function factsMayCarryNoKnownTransactionsAtAll(): void
    {
        $facts = ReconciliationFacts::of();

        self::assertSame([], $facts->known);
        self::assertSame([], $facts->outstanding);
    }

    #[Test]
    public function factsCarryTheKnownTransactionsInTheOrderGiven(): void
    {
        $facts = ReconciliationFacts::of($this->ledger('ch_1'), $this->ledger('ch_2'));

        self::assertCount(2, $facts->known);
        self::assertTrue($facts->known[0]->equals($this->ledger('ch_1')));
        self::assertTrue($facts->known[1]->equals($this->ledger('ch_2')));
    }

    #[Test]
    public function anOutstandingTransactionIsCarriedAlongsideTheKnownSet(): void
    {
        $overdue = $this->ledger('ch_old');

        $facts = ReconciliationFacts::of($this->ledger('ch_1'), $overdue)->outstanding($overdue);

        self::assertCount(2, $facts->known);
        self::assertCount(1, $facts->outstanding);
        self::assertTrue($facts->outstanding[0]->equals($overdue));
    }

    #[Test]
    public function namingNoOutstandingTransactionsDisablesTheAgeingCheck(): void
    {
        $facts = ReconciliationFacts::of($this->ledger('ch_1'))->outstanding();

        self::assertSame([], $facts->outstanding);
    }

    #[Test]
    public function anOutstandingTransactionTheLedgerDoesNotAccountForIsRejected(): void
    {
        // Two projections disagreeing is a wiring error: this transaction would be
        // chased as unsettled while any line settling it raised "matches nothing".
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An outstanding transaction must also be a known transaction.');

        ReconciliationFacts::of($this->ledger('ch_1'))->outstanding($this->ledger('ch_old'));
    }

    #[Test]
    public function namingTheOutstandingSetLeavesTheOriginalFactsUntouched(): void
    {
        $overdue = $this->ledger('ch_old');
        $facts = ReconciliationFacts::of($overdue);

        $facts->outstanding($overdue);

        self::assertSame([], $facts->outstanding);
    }
}
