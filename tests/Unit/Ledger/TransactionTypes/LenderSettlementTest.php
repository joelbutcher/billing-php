<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderSettlement;
use JoelButcher\Billing\Core\Ledger\SingleBank;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(LenderSettlement::class)]
final class LenderSettlementTest extends TestCase
{
    use PostsAgainstTheDefaultChart;

    #[Test]
    public function itIsRecordedUnderItsPermanentWireName(): void
    {
        self::assertSame('lender_settlement', new LenderSettlement()->wireName());
    }

    #[Test]
    public function itRunsForward(): void
    {
        self::assertSame(Direction::Forward, new LenderSettlement()->direction());
    }

    #[Test]
    public function itMovesTheLendersClearingIntoTheRoutedBank(): void
    {
        $context = self::context(new LenderSettlement(), 'acme_lender', banks: new SingleBank('acme_bank_gbp'));

        $declared = new LenderSettlement()->forwardPair($context);
        $posted = self::posted($context);

        self::assertSame('bank:acme_bank_gbp', $declared->debit->code);
        self::assertSame('lender_clearing:acme_lender', $declared->credit->code);
        self::assertSame('bank:acme_bank_gbp', $posted->debit->code);
        self::assertSame('lender_clearing:acme_lender', $posted->credit->code);
    }
}
