<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Chargeback;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(Chargeback::class)]
final class ChargebackTest extends TestCase
{
    use PostsAgainstTheDefaultChart;

    #[Test]
    public function itIsRecordedUnderItsPermanentWireName(): void
    {
        self::assertSame('chargeback', new Chargeback()->wireName());
    }

    #[Test]
    public function itRunsForward(): void
    {
        self::assertSame(Direction::Forward, new Chargeback()->direction());
    }

    #[Test]
    public function itReversesIncomeOutOfTheGatewaysClearing(): void
    {
        $context = self::context(new Chargeback(), 'adyen');

        $declared = new Chargeback()->forwardPair($context);
        $posted = self::posted($context);

        self::assertSame('chargebacks', $declared->debit->code);
        self::assertSame('gateway_clearing:adyen', $declared->credit->code);
        self::assertSame('chargebacks', $posted->debit->code);
        self::assertSame('gateway_clearing:adyen', $posted->credit->code);
    }
}
