<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\RefundToLender;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(RefundToLender::class)]
final class RefundToLenderTest extends TestCase
{
    use PostsAgainstTheDefaultChart;

    #[Test]
    public function itIsRecordedUnderItsPermanentWireName(): void
    {
        self::assertSame('refund_to_lender', new RefundToLender()->wireName());
    }

    #[Test]
    public function itRunsForward(): void
    {
        self::assertSame(Direction::Forward, new RefundToLender()->direction());
    }

    #[Test]
    public function itReversesIncomeOwedBackToTheLender(): void
    {
        $context = self::context(new RefundToLender(), 'acme_lender');

        $declared = new RefundToLender()->forwardPair($context);
        $posted = self::posted($context);

        self::assertSame('refunds', $declared->debit->code);
        self::assertSame('lender_clearing:acme_lender', $declared->credit->code);
        self::assertSame('refunds', $posted->debit->code);
        self::assertSame('lender_clearing:acme_lender', $posted->credit->code);
    }
}
