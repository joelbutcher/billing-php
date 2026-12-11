<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderPayment;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderSettlement;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\LenderStatementNet;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(LenderStatementNet::class)]
final class LenderStatementNetTest extends TestCase
{
    #[Test]
    public function aPositiveNetIsASettlement(): void
    {
        $net = self::net('855.00');
        $transaction = $net->transaction()->expect('a non-zero net records a transaction');

        self::assertInstanceOf(LenderSettlement::class, $transaction->type);
        self::assertTrue($transaction->money->isEqualTo(Money::of('855.00', 'GBP')));
        self::assertSame('lender_settlement', $transaction->externalRef->type);
        self::assertSame('STMT-2026-11', $transaction->externalRef->id);
        self::assertSame('txn-net-1', $transaction->id->value);
        self::assertTrue($transaction->occurredAt->isEqualTo(Instant::of(1_750_000_000)));
        self::assertFalse($net->nettedToZero());
    }

    #[Test]
    public function aNegativeNetIsAPayment(): void
    {
        $net = self::net('-150.00');
        $transaction = $net->transaction()->expect('a non-zero net records a transaction');

        self::assertInstanceOf(LenderPayment::class, $transaction->type);
        self::assertTrue($transaction->money->isEqualTo(Money::of('150.00', 'GBP')));
        self::assertSame('lender_payment', $transaction->externalRef->type);
        self::assertSame('STMT-2026-11', $transaction->externalRef->id);
        self::assertSame('acme_lender', $transaction->externalRef->provider->value);
        self::assertSame('txn-net-1', $transaction->id->value);
        self::assertTrue($transaction->occurredAt->isEqualTo(Instant::of(1_750_000_000)));
        self::assertFalse($net->nettedToZero());
    }

    #[Test]
    public function aZeroNetRecordsNothingAndIsFlagged(): void
    {
        $net = self::net('0.00');

        self::assertTrue($net->transaction()->isNone());
        self::assertTrue($net->nettedToZero());
    }

    private static function net(string $amount): LenderStatementNet
    {
        return LenderStatementNet::of(
            TransactionId::fromString('txn-net-1'),
            Provider::fromString('acme_lender'),
            Money::of($amount, 'GBP'),
            'STMT-2026-11',
            Instant::of(1_750_000_000),
        );
    }
}
