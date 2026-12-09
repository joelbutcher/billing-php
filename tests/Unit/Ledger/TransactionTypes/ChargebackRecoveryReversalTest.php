<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\ChargebackRecovery;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\ChargebackRecoveryReversal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(ChargebackRecoveryReversal::class)]
final class ChargebackRecoveryReversalTest extends TestCase
{
    use PostsAgainstTheDefaultChart;

    #[Test]
    public function itIsRecordedUnderItsPermanentWireName(): void
    {
        self::assertSame('chargeback_recovery_reversal', new ChargebackRecoveryReversal()->wireName());
    }

    #[Test]
    public function itRunsInReverse(): void
    {
        self::assertSame(Direction::Reverse, new ChargebackRecoveryReversal()->direction());
    }

    #[Test]
    public function itDeclaresTheRecoveryPairUnchanged(): void
    {
        $context = self::context(new ChargebackRecoveryReversal(), 'stripe');

        $declared = new ChargebackRecoveryReversal()->forwardPair($context);
        $recovery = new ChargebackRecovery()->forwardPair($context);

        self::assertSame('accounts_receivable', $declared->debit->code);
        self::assertTrue($declared->debit->equals($recovery->debit));
        self::assertTrue($declared->credit->equals($recovery->credit));
    }

    #[Test]
    public function itClearsWhatTheCustomerWasOwedWhenTheDisputeIsWon(): void
    {
        $posted = self::posted(self::context(new ChargebackRecoveryReversal(), 'stripe'));

        self::assertSame('chargebacks', $posted->debit->code);
        self::assertSame('accounts_receivable', $posted->credit->code);
    }
}
