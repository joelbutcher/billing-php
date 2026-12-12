<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\JournalSource;
use JoelButcher\Billing\Contracts\Ledger\JournalSourceType;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(JournalSource::class)]
#[CoversClass(JournalSourceType::class)]
final class JournalSourceTest extends TestCase
{
    #[Test]
    public function itPinsTheStableValueOfEachKind(): void
    {
        self::assertSame('transaction', JournalSourceType::Transaction->value);
        self::assertSame('event', JournalSourceType::Event->value);
    }

    #[Test]
    public function aTransactionSourceCarriesTheTransactionIdAsItsReference(): void
    {
        $source = JournalSource::fromTransaction(TransactionId::fromString('txn-1'));

        self::assertSame(JournalSourceType::Transaction, $source->type);
        self::assertSame('txn-1', $source->reference);
        self::assertTrue($source->isTransaction());
    }

    #[Test]
    public function anEventSourceCarriesAGatewayAgnosticReference(): void
    {
        $source = JournalSource::fromEvent('billing.order.placed:order-1');

        self::assertSame(JournalSourceType::Event, $source->type);
        self::assertSame('billing.order.placed:order-1', $source->reference);
        self::assertFalse($source->isTransaction());
    }

    #[Test]
    public function itRejectsAnEmptyEventReference(): void
    {
        $this->expectException(InvalidArgumentException::class);

        // Deliberately violates the non-empty-string contract to prove the runtime guard.
        JournalSource::fromEvent(''); // @phpstan-ignore argument.type
    }

    #[Test]
    public function sourcesAreEqualOnlyWhenTypeAndReferenceMatch(): void
    {
        $transaction = JournalSource::fromTransaction(TransactionId::fromString('x'));

        self::assertTrue($transaction->equals(JournalSource::fromTransaction(TransactionId::fromString('x'))));
        self::assertFalse($transaction->equals(JournalSource::fromEvent('x')), 'A different kind must differ.');
        self::assertFalse(
            $transaction->equals(JournalSource::fromTransaction(TransactionId::fromString('y'))),
            'A different reference must differ.',
        );
    }
}
