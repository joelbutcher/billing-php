<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\GoodwillCredit;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(GoodwillCredit::class)]
final class GoodwillCreditTest extends TestCase
{
    use PostsAgainstTheDefaultChart;

    #[Test]
    public function itIsRecordedUnderItsPermanentWireName(): void
    {
        self::assertSame('goodwill_credit', new GoodwillCredit()->wireName());
    }

    #[Test]
    public function itRunsForward(): void
    {
        self::assertSame(Direction::Forward, new GoodwillCredit()->direction());
    }

    #[Test]
    public function itCreditsTheBalanceAtTheBusinessesOwnCost(): void
    {
        $context = self::context(new GoodwillCredit(), residency: 'gateway:stripe');

        $declared = new GoodwillCredit()->forwardPair($context);
        $posted = self::posted($context);

        self::assertSame('goodwill_credits', $declared->debit->code);
        self::assertSame('customer_balance:gateway:stripe', $declared->credit->code);
        self::assertSame('goodwill_credits', $posted->debit->code);
        self::assertSame('customer_balance:gateway:stripe', $posted->credit->code);
    }
}
