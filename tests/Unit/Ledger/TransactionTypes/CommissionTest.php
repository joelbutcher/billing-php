<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Commission;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(Commission::class)]
final class CommissionTest extends TestCase
{
    use PostsAgainstTheDefaultChart;

    #[Test]
    public function itIsRecordedUnderItsPermanentWireName(): void
    {
        self::assertSame('commission', new Commission()->wireName());
    }

    #[Test]
    public function itRunsForward(): void
    {
        self::assertSame(Direction::Forward, new Commission()->direction());
    }

    #[Test]
    public function itEarnsIncomeFromTheLenderItIsOwedBy(): void
    {
        $context = self::context(new Commission(), 'acme_lender');

        $declared = new Commission()->forwardPair($context);
        $posted = self::posted($context);

        self::assertSame('lender_clearing:acme_lender', $declared->debit->code);
        self::assertSame('commission_income:acme_lender', $declared->credit->code);
        self::assertSame('lender_clearing:acme_lender', $posted->debit->code);
        self::assertSame('commission_income:acme_lender', $posted->credit->code);
    }
}
