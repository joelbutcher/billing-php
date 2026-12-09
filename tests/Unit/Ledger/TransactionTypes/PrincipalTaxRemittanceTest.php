<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\HoldingBasis;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\PrincipalTaxRemittance;
use JoelButcher\Billing\Contracts\Ledger\UnsupportedTransactionType;
use JoelButcher\Billing\Core\Ledger\AgencyChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\SegregatedAgencyChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\SingleBasis;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(PrincipalTaxRemittance::class)]
final class PrincipalTaxRemittanceTest extends TestCase
{
    use PostsAgainstTheDefaultChart;

    #[Test]
    public function itIsRecordedUnderItsPermanentWireName(): void
    {
        self::assertSame('principal_tax_remittance', new PrincipalTaxRemittance()->wireName());
    }

    #[Test]
    public function itRunsForward(): void
    {
        self::assertSame(Direction::Forward, new PrincipalTaxRemittance()->direction());
    }

    #[Test]
    public function itPaysThePrincipalItsTaxOutOfTheRoutedBank(): void
    {
        $posted = self::posted(self::context(new PrincipalTaxRemittance(), 'acme', chart: new AgencyChartOfAccounts()));

        self::assertSame('principal_tax_creditor:acme', $posted->debit->code);
        self::assertSame('held_money_bank:default', $posted->credit->code);
    }

    #[Test]
    public function itLeavesTheBankTheMoneysBasisRequiresOnTheSegregatedChart(): void
    {
        $posted = self::posted(self::context(
            new PrincipalTaxRemittance(),
            'acme',
            chart: new SegregatedAgencyChartOfAccounts(new SingleBasis(HoldingBasis::Principal)),
        ));

        self::assertSame('principal_tax_creditor:acme', $posted->debit->code);
        self::assertSame('principal_money_bank:default', $posted->credit->code);
    }

    #[Test]
    public function itRefusesAChartWithNoPrincipalAccount(): void
    {
        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage(
            'Transaction type "principal_tax_remittance" moves money owed onward to a principal and needs a chart',
        );

        new PrincipalTaxRemittance()->forwardPair(self::context(new PrincipalTaxRemittance(), 'acme'));
    }
}
