<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderPayment;
use JoelButcher\Billing\Core\Ledger\SingleBank;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(LenderPayment::class)]
final class LenderPaymentTest extends TestCase
{
    use PostsAgainstTheDefaultChart;

    #[Test]
    public function itIsRecordedUnderItsPermanentWireName(): void
    {
        self::assertSame('lender_payment', new LenderPayment()->wireName());
    }

    #[Test]
    public function itRunsForward(): void
    {
        self::assertSame(Direction::Forward, new LenderPayment()->direction());
    }

    #[Test]
    public function itMovesTheRoutedBankIntoTheLendersClearing(): void
    {
        $context = self::context(new LenderPayment(), 'acme_lender', banks: new SingleBank('acme_bank_gbp'));

        $declared = new LenderPayment()->forwardPair($context);
        $posted = self::posted($context);

        self::assertSame('lender_clearing:acme_lender', $declared->debit->code);
        self::assertSame('bank:acme_bank_gbp', $declared->credit->code);
        self::assertSame('lender_clearing:acme_lender', $posted->debit->code);
        self::assertSame('bank:acme_bank_gbp', $posted->credit->code);
    }
}
