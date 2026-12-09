<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\WriteOff;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(WriteOff::class)]
final class WriteOffTest extends TestCase
{
    use PostsAgainstTheDefaultChart;

    #[Test]
    public function itIsRecordedUnderItsPermanentWireName(): void
    {
        self::assertSame('write_off', new WriteOff()->wireName());
    }

    #[Test]
    public function itRunsForward(): void
    {
        self::assertSame(Direction::Forward, new WriteOff()->direction());
    }

    #[Test]
    public function itGivesUpTheReceivableAsACost(): void
    {
        $context = self::context(new WriteOff());

        $declared = new WriteOff()->forwardPair($context);
        $posted = self::posted($context);

        self::assertSame('bad_debt', $declared->debit->code);
        self::assertSame('accounts_receivable', $declared->credit->code);
        self::assertSame('bad_debt', $posted->debit->code);
        self::assertSame('accounts_receivable', $posted->credit->code);
    }
}
