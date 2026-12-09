<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Payout;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\PayoutReversal;
use JoelButcher\Billing\Contracts\Ledger\UnroutablePayout;
use JoelButcher\Billing\Core\Ledger\BankPerCurrency;
use JoelButcher\Billing\Core\Ledger\SingleBank;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(PayoutReversal::class)]
final class PayoutReversalTest extends TestCase
{
    use PostsAgainstTheDefaultChart;

    #[Test]
    public function itIsRecordedUnderItsPermanentWireName(): void
    {
        self::assertSame('payout_reversal', new PayoutReversal()->wireName());
    }

    #[Test]
    public function itRunsInReverse(): void
    {
        self::assertSame(Direction::Reverse, new PayoutReversal()->direction());
    }

    #[Test]
    public function itDeclaresThePayoutPairUnchanged(): void
    {
        $context = self::context(new PayoutReversal(), 'adyen', banks: new SingleBank('acme_bank_gbp'));

        $declared = new PayoutReversal()->forwardPair($context);
        $reversed = new Payout()->forwardPair($context);

        self::assertSame('bank:acme_bank_gbp', $declared->debit->code);
        self::assertSame('gateway_clearing:adyen', $declared->credit->code);
        self::assertTrue($declared->debit->equals($reversed->debit));
        self::assertTrue($declared->credit->equals($reversed->credit));
    }

    #[Test]
    public function itPullsMoneyOutOfTheRoutedBankBackIntoTheGatewaysClearing(): void
    {
        $posted = self::posted(self::context(new PayoutReversal(), 'adyen', banks: new SingleBank('acme_bank_gbp')));

        self::assertSame('gateway_clearing:adyen', $posted->debit->code);
        self::assertSame('bank:acme_bank_gbp', $posted->credit->code);
    }

    #[Test]
    public function aCurrencyNoBankIsRoutedForIsRefusedRatherThanPulledFromTheWrongAccount(): void
    {
        $this->expectException(UnroutablePayout::class);

        self::posted(self::context(new PayoutReversal(), banks: new BankPerCurrency()->route('EUR', 'acme_bank_eur')));
    }
}
