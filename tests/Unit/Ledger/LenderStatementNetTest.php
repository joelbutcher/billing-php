<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Financing\LenderStatementId;
use JoelButcher\Billing\Contracts\Financing\LenderStatementReport;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderPayment;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderSettlement;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\LenderStatementNet;
use JoelButcher\Ledger\Contracts\TransactionId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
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

    #[Test]
    public function aStatementNetIsProvenancedToTheStatement(): void
    {
        $net = self::statementNet('500.00');
        $transaction = $net->transaction()->expect('a non-zero net records a transaction');

        self::assertInstanceOf(LenderSettlement::class, $transaction->type);
        self::assertTrue($transaction->money->isEqualTo(Money::of('500.00', 'GBP')));
        self::assertSame(ProvenanceType::LenderStatement->value, $transaction->provenance->type);
        self::assertSame('lst_1', $transaction->provenance->reference);
        self::assertSame('acme_lender', $transaction->externalRef->provider->value);
        self::assertSame('lender_settlement', $transaction->externalRef->type);
        self::assertSame('STMT-2026-11', $transaction->externalRef->id);
        self::assertSame('txn-net-1', $transaction->id->value);
        self::assertTrue($transaction->occurredAt->isEqualTo(Instant::of(1_750_000_000)));
        self::assertFalse($net->nettedToZero());
    }

    #[Test]
    public function aNegativeStatementNetIsALenderPaymentOfTheMagnitude(): void
    {
        $net = self::statementNet('-799.50');
        $transaction = $net->transaction()->expect('a non-zero net records a transaction');

        self::assertInstanceOf(LenderPayment::class, $transaction->type);
        self::assertTrue($transaction->money->isEqualTo(Money::of('799.50', 'GBP')));
        self::assertSame(ProvenanceType::LenderStatement->value, $transaction->provenance->type);
        self::assertSame('lst_1', $transaction->provenance->reference);
        self::assertSame('acme_lender', $transaction->externalRef->provider->value);
        self::assertSame('lender_payment', $transaction->externalRef->type);
        self::assertSame('STMT-2026-11', $transaction->externalRef->id);
        self::assertTrue($transaction->occurredAt->isEqualTo(Instant::of(1_750_000_000)));
    }

    #[Test]
    public function aZeroStatementNetRecordsNothing(): void
    {
        $net = self::statementNet('0.00');

        self::assertTrue($net->transaction()->isNone());
        self::assertTrue($net->nettedToZero());
    }

    #[Test]
    public function aNetBookedByHandStillProvenancesManually(): void
    {
        $transaction = self::net('855.00')->transaction()->expect('a non-zero net records a transaction');

        self::assertSame(ProvenanceType::Manual->value, $transaction->provenance->type);
        self::assertSame('STMT-2026-11', $transaction->provenance->reference);
    }

    #[Test]
    #[DataProvider('everyNet')]
    public function aStatementNeedsAReferenceWhicheverWayItNetted(string $amount): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A lender statement needs a reference.');

        self::net($amount, '');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function everyNet(): iterable
    {
        yield 'positive' => ['855.00'];
        yield 'negative' => ['-150.00'];
        yield 'zero' => ['0.00'];
    }

    private static function statementNet(string $amount): LenderStatementNet
    {
        return LenderStatementNet::fromStatement(
            TransactionId::fromString('txn-net-1'),
            LenderStatementId::fromString('lst_1'),
            new LenderStatementReport(
                Provider::fromString('acme_lender'),
                'STMT-2026-11',
                Money::of($amount, 'GBP'),
                Instant::of(1_750_000_000),
            ),
        );
    }

    private static function net(string $amount, string $reference = 'STMT-2026-11'): LenderStatementNet
    {
        return LenderStatementNet::of(
            TransactionId::fromString('txn-net-1'),
            Provider::fromString('acme_lender'),
            Money::of($amount, 'GBP'),
            $reference,
            Instant::of(1_750_000_000),
        );
    }
}
