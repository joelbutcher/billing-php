<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderAdvance;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(LenderAdvance::class)]
final class LenderAdvanceTest extends TestCase
{
    use PostsAgainstTheDefaultChart;

    #[Test]
    public function itIsRecordedUnderItsPermanentWireName(): void
    {
        self::assertSame('lender_advance', new LenderAdvance()->wireName());
    }

    #[Test]
    public function itRunsForward(): void
    {
        self::assertSame(Direction::Forward, new LenderAdvance()->direction());
    }

    #[Test]
    public function itMovesASettledReceivableIntoTheLendersClearing(): void
    {
        $context = self::context(new LenderAdvance(), 'acme_lender');

        $declared = new LenderAdvance()->forwardPair($context);
        $posted = self::posted($context);

        self::assertSame('lender_clearing:acme_lender', $declared->debit->code);
        self::assertSame('accounts_receivable', $declared->credit->code);
        self::assertSame('lender_clearing:acme_lender', $posted->debit->code);
        self::assertSame('accounts_receivable', $posted->credit->code);
    }
}
