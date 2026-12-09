<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\WriteOff;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\WriteOffReversal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(WriteOffReversal::class)]
final class WriteOffReversalTest extends TestCase
{
    use PostsAgainstTheDefaultChart;

    #[Test]
    public function itIsRecordedUnderItsPermanentWireName(): void
    {
        self::assertSame('write_off_reversal', new WriteOffReversal()->wireName());
    }

    #[Test]
    public function itRunsInReverse(): void
    {
        self::assertSame(Direction::Reverse, new WriteOffReversal()->direction());
    }

    #[Test]
    public function itDeclaresTheWriteOffPairUnchanged(): void
    {
        $context = self::context(new WriteOffReversal());

        $declared = new WriteOffReversal()->forwardPair($context);
        $writeOff = new WriteOff()->forwardPair($context);

        self::assertSame('bad_debt', $declared->debit->code);
        self::assertTrue($declared->debit->equals($writeOff->debit));
        self::assertTrue($declared->credit->equals($writeOff->credit));
    }

    #[Test]
    public function itGivesBackTheLossAndTheReceivable(): void
    {
        $posted = self::posted(self::context(new WriteOffReversal()));

        self::assertSame('accounts_receivable', $posted->debit->code);
        self::assertSame('bad_debt', $posted->credit->code);
    }
}
