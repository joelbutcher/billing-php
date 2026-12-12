<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Fee;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\FeeReversal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(FeeReversal::class)]
final class FeeReversalTest extends TestCase
{
    use PostsAgainstTheDefaultChart;

    #[Test]
    public function itIsRecordedUnderItsPermanentWireName(): void
    {
        self::assertSame('fee_reversal', new FeeReversal()->wireName());
    }

    #[Test]
    public function itRunsInReverse(): void
    {
        self::assertSame(Direction::Reverse, new FeeReversal()->direction());
    }

    #[Test]
    public function itDeclaresTheFeePairUnchanged(): void
    {
        $context = self::context(new FeeReversal(), 'adyen');

        $declared = new FeeReversal()->forwardPair($context);
        $reversed = new Fee()->forwardPair($context);

        self::assertSame('gateway_fees:adyen', $declared->debit->code);
        self::assertSame('gateway_clearing:adyen', $declared->credit->code);
        self::assertTrue($declared->debit->equals($reversed->debit));
        self::assertTrue($declared->credit->equals($reversed->credit));
    }

    #[Test]
    public function itReturnsTheFeeToTheGatewaysClearingAndRelievesTheFeeExpense(): void
    {
        $posted = self::posted(self::context(new FeeReversal(), 'adyen'));

        self::assertSame('gateway_clearing:adyen', $posted->debit->code);
        self::assertSame('gateway_fees:adyen', $posted->credit->code);
    }
}
