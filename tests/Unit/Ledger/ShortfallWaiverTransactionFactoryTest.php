<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\ShortfallWaiver;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\DefaultPostingPolicy;
use JoelButcher\Billing\Core\Ledger\ShortfallWaiverTransactionFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(ShortfallWaiverTransactionFactory::class)]
final class ShortfallWaiverTransactionFactoryTest extends TestCase
{
    private static function waiver(string $amount = '200.00', string $reference = 'WVR-1'): Transaction
    {
        return ShortfallWaiverTransactionFactory::forWaiver(
            TransactionId::fromString('txn-waiver-1'),
            OrderId::fromString('order-1'),
            Money::of($amount, 'GBP'),
            $reference,
            Instant::of(1_750_000_000),
        );
    }

    #[Test]
    public function itBuildsAWaiverOfTheAmountTheBusinessAbsorbs(): void
    {
        $transaction = self::waiver();

        self::assertSame('txn-waiver-1', $transaction->id->value);
        self::assertInstanceOf(ShortfallWaiver::class, $transaction->type);
        self::assertTrue($transaction->money->isEqualTo(Money::of('200.00', 'GBP')));
        self::assertTrue($transaction->occurredAt->isEqualTo(Instant::of(1_750_000_000)));
        self::assertSame([], $transaction->taxes);
    }

    #[Test]
    public function itIsRecordedAsAManualDecisionUnderTheBusinessesOwnReference(): void
    {
        $transaction = self::waiver();

        self::assertSame(ProvenanceType::Manual, $transaction->provenance->type);
        self::assertSame('WVR-1', $transaction->provenance->reference);
        self::assertSame('internal', $transaction->externalRef->provider->value);
        self::assertSame('shortfall_waiver', $transaction->externalRef->type);
        self::assertSame('WVR-1', $transaction->externalRef->id);
    }

    #[Test]
    public function aWaiverPostsFromWaiversToAccountsReceivable(): void
    {
        $entry = new DefaultPostingPolicy()->post(self::waiver(), new DefaultChartOfAccounts());
        $lines = [];

        foreach ($entry->lines as $line) {
            $lines[] = [$line->account->code, $line->isDebit(), (string) $line->amount->getAmount()];
        }

        self::assertSame(
            [
                ['waivers',             true,  '200.00'],
                ['accounts_receivable', false, '200.00'],
            ],
            $lines,
        );
    }

    #[Test]
    public function aWaiverMustBePositive(): void
    {
        $this->expectException(InvalidArgumentException::class);

        self::waiver('0.00');
    }

    #[Test]
    public function aWaiverNeedsAReference(): void
    {
        $this->expectException(InvalidArgumentException::class);

        self::waiver('200.00', '');
    }
}
