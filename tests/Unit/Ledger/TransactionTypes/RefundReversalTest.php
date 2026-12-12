<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Refund;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\RefundReversal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(RefundReversal::class)]
final class RefundReversalTest extends TestCase
{
    use PostsAgainstTheDefaultChart;

    #[Test]
    public function itIsRecordedUnderItsPermanentWireName(): void
    {
        self::assertSame('refund_reversal', new RefundReversal()->wireName());
    }

    #[Test]
    public function itRunsInReverse(): void
    {
        self::assertSame(Direction::Reverse, new RefundReversal()->direction());
    }

    #[Test]
    public function itDeclaresTheRefundPairUnchanged(): void
    {
        $context = self::context(new RefundReversal(), 'adyen');

        $declared = new RefundReversal()->forwardPair($context);
        $reversed = new Refund()->forwardPair($context);

        self::assertSame('refunds', $declared->debit->code);
        self::assertSame('gateway_clearing:adyen', $declared->credit->code);
        self::assertTrue($declared->debit->equals($reversed->debit));
        self::assertTrue($declared->credit->equals($reversed->credit));
    }

    #[Test]
    public function itTakesTheRefundBackIntoTheGatewaysClearing(): void
    {
        $posted = self::posted(self::context(new RefundReversal(), 'adyen'));

        self::assertSame('gateway_clearing:adyen', $posted->debit->code);
        self::assertSame('refunds', $posted->credit->code);
    }
}
