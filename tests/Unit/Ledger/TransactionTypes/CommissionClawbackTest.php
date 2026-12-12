<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\CommissionClawback;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(CommissionClawback::class)]
final class CommissionClawbackTest extends TestCase
{
    use PostsAgainstTheDefaultChart;

    #[Test]
    public function itIsRecordedUnderItsPermanentWireName(): void
    {
        self::assertSame('commission_clawback', new CommissionClawback()->wireName());
    }

    #[Test]
    public function itRunsForward(): void
    {
        self::assertSame(Direction::Forward, new CommissionClawback()->direction());
    }

    #[Test]
    public function itReducesTheCommissionEarnedFromTheLender(): void
    {
        $context = self::context(new CommissionClawback(), 'acme_lender');

        $declared = new CommissionClawback()->forwardPair($context);
        $posted = self::posted($context);

        self::assertSame('commission_income:acme_lender', $declared->debit->code);
        self::assertSame('lender_clearing:acme_lender', $declared->credit->code);
        self::assertSame('commission_income:acme_lender', $posted->debit->code);
        self::assertSame('lender_clearing:acme_lender', $posted->credit->code);
    }
}
