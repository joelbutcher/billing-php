<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\BalanceCredit;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\BalanceDebit;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(BalanceDebit::class)]
final class BalanceDebitTest extends TestCase
{
    use PostsAgainstTheDefaultChart;

    #[Test]
    public function itIsRecordedUnderItsPermanentWireName(): void
    {
        self::assertSame('balance_debit', new BalanceDebit()->wireName());
    }

    #[Test]
    public function itRunsInReverse(): void
    {
        self::assertSame(Direction::Reverse, new BalanceDebit()->direction());
    }

    #[Test]
    public function itDeclaresTheBalanceCreditPairUnchanged(): void
    {
        $context = self::context(new BalanceDebit(), residency: 'gateway:stripe');

        $declared = new BalanceDebit()->forwardPair($context);
        $reversed = new BalanceCredit()->forwardPair($context);

        self::assertSame('accounts_receivable', $declared->debit->code);
        self::assertSame('customer_balance:gateway:stripe', $declared->credit->code);
        self::assertTrue($declared->debit->equals($reversed->debit));
        self::assertTrue($declared->credit->equals($reversed->credit));
    }

    #[Test]
    public function itAppliesTheBalanceInTheContextsResidencyAgainstTheReceivable(): void
    {
        $posted = self::posted(self::context(new BalanceDebit(), residency: 'gateway:stripe'));

        self::assertSame('customer_balance:gateway:stripe', $posted->debit->code);
        self::assertSame('accounts_receivable', $posted->credit->code);
    }
}
