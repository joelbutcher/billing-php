<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\ChargebackRecovery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(ChargebackRecovery::class)]
final class ChargebackRecoveryTest extends TestCase
{
    use PostsAgainstTheDefaultChart;

    #[Test]
    public function itIsRecordedUnderItsPermanentWireName(): void
    {
        self::assertSame('chargeback_recovery', new ChargebackRecovery()->wireName());
    }

    #[Test]
    public function itRunsForward(): void
    {
        self::assertSame(Direction::Forward, new ChargebackRecovery()->direction());
    }

    #[Test]
    public function itRaisesTheChargebackAgainstTheCustomer(): void
    {
        $context = self::context(new ChargebackRecovery(), 'stripe');

        $declared = new ChargebackRecovery()->forwardPair($context);
        $posted = self::posted($context);

        self::assertSame('accounts_receivable', $declared->debit->code);
        self::assertSame('chargebacks', $declared->credit->code);
        self::assertSame('accounts_receivable', $posted->debit->code);
        self::assertSame('chargebacks', $posted->credit->code);
    }
}
