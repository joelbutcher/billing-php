<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\RecordsSupply;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\AdditionalCharge;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(AdditionalCharge::class)]
final class AdditionalChargeTest extends TestCase
{
    use PostsAgainstTheDefaultChart;

    #[Test]
    public function itIsRecordedUnderItsPermanentWireName(): void
    {
        self::assertSame('additional_charge', new AdditionalCharge()->wireName());
    }

    #[Test]
    public function itRunsForward(): void
    {
        self::assertSame(Direction::Forward, new AdditionalCharge()->direction());
    }

    #[Test]
    public function itRecordsASupplySoItMayCarryTheTaxItRaises(): void
    {
        self::assertInstanceOf(RecordsSupply::class, new AdditionalCharge());
    }

    #[Test]
    public function itIncreasesWhatTheCustomerOwes(): void
    {
        $context = self::context(new AdditionalCharge());

        $declared = new AdditionalCharge()->forwardPair($context);
        $posted = self::posted($context);

        self::assertSame('accounts_receivable', $declared->debit->code);
        self::assertSame('revenue', $declared->credit->code);
        self::assertSame('accounts_receivable', $posted->debit->code);
        self::assertSame('revenue', $posted->credit->code);
    }
}
