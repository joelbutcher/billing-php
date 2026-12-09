<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\RefundToBalance;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(RefundToBalance::class)]
final class RefundToBalanceTest extends TestCase
{
    use PostsAgainstTheDefaultChart;

    #[Test]
    public function itIsRecordedUnderItsPermanentWireName(): void
    {
        self::assertSame('refund_to_balance', new RefundToBalance()->wireName());
    }

    #[Test]
    public function itRunsForward(): void
    {
        self::assertSame(Direction::Forward, new RefundToBalance()->direction());
    }

    #[Test]
    public function itReversesIncomeOntoTheBalanceWithoutTouchingTheBank(): void
    {
        $context = self::context(new RefundToBalance(), residency: 'gateway:stripe');

        $declared = new RefundToBalance()->forwardPair($context);
        $posted = self::posted($context);

        self::assertSame('refunds', $declared->debit->code);
        self::assertSame('customer_balance:gateway:stripe', $declared->credit->code);
        self::assertSame('refunds', $posted->debit->code);
        self::assertSame('customer_balance:gateway:stripe', $posted->credit->code);
    }
}
