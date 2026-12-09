<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Chargeback;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\ChargebackReversal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(ChargebackReversal::class)]
final class ChargebackReversalTest extends TestCase
{
    use PostsAgainstTheDefaultChart;

    #[Test]
    public function itIsRecordedUnderItsPermanentWireName(): void
    {
        self::assertSame('chargeback_reversal', new ChargebackReversal()->wireName());
    }

    #[Test]
    public function itRunsInReverse(): void
    {
        self::assertSame(Direction::Reverse, new ChargebackReversal()->direction());
    }

    #[Test]
    public function itDeclaresTheChargebackPairUnchanged(): void
    {
        $context = self::context(new ChargebackReversal(), 'adyen');

        $declared = new ChargebackReversal()->forwardPair($context);
        $reversed = new Chargeback()->forwardPair($context);

        self::assertSame('chargebacks', $declared->debit->code);
        self::assertSame('gateway_clearing:adyen', $declared->credit->code);
        self::assertTrue($declared->debit->equals($reversed->debit));
        self::assertTrue($declared->credit->equals($reversed->credit));
    }

    #[Test]
    public function itReturnsWhatAChargebackTookToTheGatewaysClearing(): void
    {
        $posted = self::posted(self::context(new ChargebackReversal(), 'adyen'));

        self::assertSame('gateway_clearing:adyen', $posted->debit->code);
        self::assertSame('chargebacks', $posted->credit->code);
    }
}
