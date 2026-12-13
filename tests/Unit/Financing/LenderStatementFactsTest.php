<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Financing;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Financing\LenderStatementFacts;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Charge;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(LenderStatementFacts::class)]
final class LenderStatementFactsTest extends TestCase
{
    private function ledger(string $id): Transaction
    {
        return new Transaction(
            TransactionId::fromString('txn-' . $id),
            new Charge(),
            Money::of('100.00', 'GBP'),
            new ExternalRef(Provider::fromString('acme_lender'), 'advance', $id),
            new Provenance(ProvenanceType::LenderAdvance, 'adv-' . $id),
            Instant::of(1_750_000_000),
        );
    }

    #[Test]
    public function factsKeepTheKnownTransactionsInOrder(): void
    {
        $first = $this->ledger('ADV-1');
        $second = $this->ledger('ADV-2');

        $facts = LenderStatementFacts::of($first, $second);

        self::assertCount(2, $facts->known);
        self::assertSame($first, $facts->known[0]);
        self::assertSame($second, $facts->known[1]);
    }

    #[Test]
    public function factsMayCarryNoKnownTransactionsAtAll(): void
    {
        self::assertSame([], LenderStatementFacts::of()->known);
    }
}
