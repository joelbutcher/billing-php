<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Fee;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(Fee::class)]
final class FeeTest extends TestCase
{
    use PostsAgainstTheDefaultChart;

    #[Test]
    public function itIsRecordedUnderItsPermanentWireName(): void
    {
        self::assertSame('fee', new Fee()->wireName());
    }

    #[Test]
    public function itRunsForward(): void
    {
        self::assertSame(Direction::Forward, new Fee()->direction());
    }

    #[Test]
    public function itCostsTheProvidersFeeOutOfItsClearing(): void
    {
        $context = self::context(new Fee(), 'adyen');

        $declared = new Fee()->forwardPair($context);
        $posted = self::posted($context);

        self::assertSame('gateway_fees:adyen', $declared->debit->code);
        self::assertSame('gateway_clearing:adyen', $declared->credit->code);
        self::assertSame('gateway_fees:adyen', $posted->debit->code);
        self::assertSame('gateway_clearing:adyen', $posted->credit->code);
    }
}
