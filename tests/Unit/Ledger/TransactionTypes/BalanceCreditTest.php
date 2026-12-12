<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\BalanceCredit;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(BalanceCredit::class)]
final class BalanceCreditTest extends TestCase
{
    use PostsAgainstTheDefaultChart;

    #[Test]
    public function itIsRecordedUnderItsPermanentWireName(): void
    {
        self::assertSame('balance_credit', new BalanceCredit()->wireName());
    }

    #[Test]
    public function itRunsForward(): void
    {
        self::assertSame(Direction::Forward, new BalanceCredit()->direction());
    }

    #[Test]
    public function itMovesTheCustomersOwnMoneyOntoTheirBalanceInTheContextsResidency(): void
    {
        $context = self::context(new BalanceCredit(), residency: 'gateway:stripe');

        $declared = new BalanceCredit()->forwardPair($context);
        $posted = self::posted($context);

        self::assertSame('accounts_receivable', $declared->debit->code);
        self::assertSame('customer_balance:gateway:stripe', $declared->credit->code);
        self::assertSame('accounts_receivable', $posted->debit->code);
        self::assertSame('customer_balance:gateway:stripe', $posted->credit->code);
    }
}
