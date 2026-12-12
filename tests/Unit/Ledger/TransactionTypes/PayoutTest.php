<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Payout;
use JoelButcher\Billing\Core\Ledger\SingleBank;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(Payout::class)]
final class PayoutTest extends TestCase
{
    use PostsAgainstTheDefaultChart;

    #[Test]
    public function itIsRecordedUnderItsPermanentWireName(): void
    {
        self::assertSame('payout', new Payout()->wireName());
    }

    #[Test]
    public function itRunsForward(): void
    {
        self::assertSame(Direction::Forward, new Payout()->direction());
    }

    #[Test]
    public function itMovesTheGatewaysClearingIntoTheRoutedBank(): void
    {
        $context = self::context(new Payout(), 'adyen', banks: new SingleBank('acme_bank_gbp'));

        $declared = new Payout()->forwardPair($context);
        $posted = self::posted($context);

        self::assertSame('bank:acme_bank_gbp', $declared->debit->code);
        self::assertSame('gateway_clearing:adyen', $declared->credit->code);
        self::assertSame('bank:acme_bank_gbp', $posted->debit->code);
        self::assertSame('gateway_clearing:adyen', $posted->credit->code);
    }
}
