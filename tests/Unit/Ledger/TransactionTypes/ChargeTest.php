<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Charge;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(Charge::class)]
final class ChargeTest extends TestCase
{
    use PostsAgainstTheDefaultChart;

    #[Test]
    public function itIsRecordedUnderItsPermanentWireName(): void
    {
        self::assertSame('charge', new Charge()->wireName());
    }

    #[Test]
    public function itRunsForward(): void
    {
        self::assertSame(Direction::Forward, new Charge()->direction());
    }

    #[Test]
    public function itMovesASettledReceivableIntoTheGatewaysClearing(): void
    {
        $context = self::context(new Charge(), 'adyen');

        $declared = new Charge()->forwardPair($context);
        $posted = self::posted($context);

        self::assertSame('gateway_clearing:adyen', $declared->debit->code);
        self::assertSame('accounts_receivable', $declared->credit->code);
        self::assertSame('gateway_clearing:adyen', $posted->debit->code);
        self::assertSame('accounts_receivable', $posted->credit->code);
    }
}
