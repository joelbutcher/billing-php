<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\ReversesSupply;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\PriceReduction;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(PriceReduction::class)]
final class PriceReductionTest extends TestCase
{
    use PostsAgainstTheDefaultChart;

    #[Test]
    public function itIsRecordedUnderItsPermanentWireName(): void
    {
        self::assertSame('price_reduction', new PriceReduction()->wireName());
    }

    #[Test]
    public function itRunsForward(): void
    {
        self::assertSame(Direction::Forward, new PriceReduction()->direction());
    }

    #[Test]
    public function itReversesASupplySoItMayCarryTheTaxItRelieves(): void
    {
        self::assertInstanceOf(ReversesSupply::class, new PriceReduction());
    }

    #[Test]
    public function itReducesWhatTheCustomerOwesAgainstContraIncome(): void
    {
        $context = self::context(new PriceReduction());

        $declared = new PriceReduction()->forwardPair($context);
        $posted = self::posted($context);

        self::assertSame('credit_notes', $declared->debit->code);
        self::assertSame('accounts_receivable', $declared->credit->code);
        self::assertSame('credit_notes', $posted->debit->code);
        self::assertSame('accounts_receivable', $posted->credit->code);
    }
}
