<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\CustomerBalance;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\CustomerBalance\WithdrawalId;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\BalancePayout;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\CustomerBalance\BalancePayoutTransactionFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(BalancePayoutTransactionFactory::class)]
final class BalancePayoutTransactionFactoryTest extends TestCase
{
    #[Test]
    public function aWithdrawalIsRecordedAsABalancePayoutAgainstTheGatewaysRefund(): void
    {
        $refund = new ExternalRef(Provider::fromString('stripe'), 'refund', 're_123');

        $transaction = BalancePayoutTransactionFactory::forWithdrawal(
            CustomerBalanceId::fromString('balance-1'),
            Money::of('16.00', 'GBP'),
            $refund,
            TransactionId::fromString('txn-9'),
            Instant::of(1_750_000_000),
        );

        self::assertEquals(new BalancePayout(), $transaction->type);
        self::assertTrue(TransactionId::fromString('txn-9')->equals($transaction->id));
        self::assertTrue(Money::of('16.00', 'GBP')->isEqualTo($transaction->money));
        self::assertEquals($refund, $transaction->externalRef);
        self::assertEquals(new Provenance(ProvenanceType::CustomerBalance, 'balance-1'), $transaction->provenance);
        self::assertTrue(Instant::of(1_750_000_000)->isEqualTo($transaction->occurredAt));
        self::assertSame([], $transaction->taxes);
    }

    #[Test]
    public function aWithdrawalsPayoutIdIsDerivedFromTheBalanceAndTheWithdrawalSoItIsPostedOnce(): void
    {
        self::assertSame(
            'balance_payout:bal-1:wd-7',
            BalancePayoutTransactionFactory::transactionIdFor(
                CustomerBalanceId::fromString('bal-1'),
                WithdrawalId::fromString('wd-7'),
            )->value,
        );
    }

    #[Test]
    public function twoBalancesUsingTheSameWithdrawalIdPostToOneLedgerUnderDifferentIds(): void
    {
        $first = BalancePayoutTransactionFactory::transactionIdFor(
            CustomerBalanceId::fromString('bal-1'),
            WithdrawalId::fromString('wd-1'),
        );
        $second = BalancePayoutTransactionFactory::transactionIdFor(
            CustomerBalanceId::fromString('bal-2'),
            WithdrawalId::fromString('wd-1'),
        );

        self::assertFalse($first->equals($second));
    }

    #[Test]
    public function aSeparatorInsideAnIdCannotMakeTwoPayoutsCollide(): void
    {
        $first = BalancePayoutTransactionFactory::transactionIdFor(
            CustomerBalanceId::fromString('a:b'),
            WithdrawalId::fromString('c'),
        );
        $second = BalancePayoutTransactionFactory::transactionIdFor(
            CustomerBalanceId::fromString('a'),
            WithdrawalId::fromString('b:c'),
        );

        self::assertSame('balance_payout:a%3Ab:c', $first->value);
        self::assertFalse($first->equals($second));
    }
}
