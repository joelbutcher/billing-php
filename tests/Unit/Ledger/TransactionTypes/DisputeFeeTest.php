<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\DisputeFee;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(DisputeFee::class)]
final class DisputeFeeTest extends TestCase
{
    use PostsAgainstTheDefaultChart;

    #[Test]
    public function itIsRecordedUnderItsPermanentWireName(): void
    {
        self::assertSame('dispute_fee', new DisputeFee()->wireName());
    }

    #[Test]
    public function itRunsForward(): void
    {
        self::assertSame(Direction::Forward, new DisputeFee()->direction());
    }

    #[Test]
    public function itCostsTheDisputeApartFromProcessingFees(): void
    {
        $context = self::context(new DisputeFee(), 'adyen');

        $declared = new DisputeFee()->forwardPair($context);
        $posted = self::posted($context);

        self::assertSame('dispute_fees:adyen', $declared->debit->code);
        self::assertSame('gateway_clearing:adyen', $declared->credit->code);
        self::assertSame('dispute_fees:adyen', $posted->debit->code);
        self::assertSame('gateway_clearing:adyen', $posted->credit->code);
    }
}
