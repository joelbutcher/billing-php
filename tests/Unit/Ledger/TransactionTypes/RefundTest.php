<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Refund;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(Refund::class)]
final class RefundTest extends TestCase
{
    use PostsAgainstTheDefaultChart;

    #[Test]
    public function itIsRecordedUnderItsPermanentWireName(): void
    {
        self::assertSame('refund', new Refund()->wireName());
    }

    #[Test]
    public function itRunsForward(): void
    {
        self::assertSame(Direction::Forward, new Refund()->direction());
    }

    #[Test]
    public function itReversesIncomeOutOfTheGatewaysClearing(): void
    {
        $context = self::context(new Refund(), 'adyen');

        $declared = new Refund()->forwardPair($context);
        $posted = self::posted($context);

        self::assertSame('refunds', $declared->debit->code);
        self::assertSame('gateway_clearing:adyen', $declared->credit->code);
        self::assertSame('refunds', $posted->debit->code);
        self::assertSame('gateway_clearing:adyen', $posted->credit->code);
    }
}
