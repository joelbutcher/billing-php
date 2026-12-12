<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\AdvanceClawback;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(AdvanceClawback::class)]
final class AdvanceClawbackTest extends TestCase
{
    use PostsAgainstTheDefaultChart;

    #[Test]
    public function itIsRecordedUnderItsPermanentWireName(): void
    {
        self::assertSame('advance_clawback', new AdvanceClawback()->wireName());
    }

    #[Test]
    public function itRunsForward(): void
    {
        self::assertSame(Direction::Forward, new AdvanceClawback()->direction());
    }

    #[Test]
    public function itReversesIncomeOwedBackToTheLender(): void
    {
        $context = self::context(new AdvanceClawback(), 'acme_lender');

        $declared = new AdvanceClawback()->forwardPair($context);
        $posted = self::posted($context);

        self::assertSame('clawbacks', $declared->debit->code);
        self::assertSame('lender_clearing:acme_lender', $declared->credit->code);
        self::assertSame('clawbacks', $posted->debit->code);
        self::assertSame('lender_clearing:acme_lender', $posted->credit->code);
    }
}
