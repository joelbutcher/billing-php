<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\HoldingBasis;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\TransferFromOperating;
use JoelButcher\Billing\Contracts\Ledger\UnroutablePayout;
use JoelButcher\Billing\Contracts\Ledger\UnsupportedTransactionType;
use JoelButcher\Billing\Core\Ledger\AgencyChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\SegregatedAgencyChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\SingleBasis;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(TransferFromOperating::class)]
final class TransferFromOperatingTest extends TestCase
{
    use PostsAgainstTheDefaultChart;

    #[Test]
    public function itIsRecordedUnderItsPermanentWireName(): void
    {
        self::assertSame('transfer_from_operating', new TransferFromOperating()->wireName());
    }

    #[Test]
    public function itRunsForward(): void
    {
        self::assertSame(Direction::Forward, new TransferFromOperating()->direction());
    }

    #[Test]
    public function itFundsTheCustomerMoneyAccountFromTheOperatingAccount(): void
    {
        $posted = self::posted(self::context(
            new TransferFromOperating(),
            chart: new SegregatedAgencyChartOfAccounts(new SingleBasis(HoldingBasis::Customers)),
        ));

        self::assertSame('customer_money_bank:default', $posted->debit->code);
        self::assertSame('operating_bank:default', $posted->credit->code);
    }

    #[Test]
    public function itFundsThePrincipalMoneyAccountFromTheOperatingAccount(): void
    {
        $posted = self::posted(self::context(
            new TransferFromOperating(),
            chart: new SegregatedAgencyChartOfAccounts(new SingleBasis(HoldingBasis::Principal)),
        ));

        self::assertSame('principal_money_bank:default', $posted->debit->code);
        self::assertSame('operating_bank:default', $posted->credit->code);
    }

    #[Test]
    public function itRefusesMoneyRoutedToTheOwnBasis(): void
    {
        $this->expectException(UnroutablePayout::class);
        $this->expectExceptionMessage('"transfer_from_operating" moves money held for others');

        self::posted(self::context(
            new TransferFromOperating(),
            chart: new SegregatedAgencyChartOfAccounts(new SingleBasis(HoldingBasis::Own)),
        ));
    }

    #[Test]
    public function itRefusesAChartWithOneKindOfBank(): void
    {
        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage('"transfer_from_operating" moves money between the operating account');

        self::posted(self::context(new TransferFromOperating(), chart: new AgencyChartOfAccounts()));
    }
}
