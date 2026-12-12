<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger\TransactionTypes;

use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\PrincipalRemittance;
use JoelButcher\Billing\Contracts\Ledger\UnsupportedTransactionType;
use JoelButcher\Billing\Core\Ledger\AgencyChartOfAccounts;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(PrincipalRemittance::class)]
final class PrincipalRemittanceTest extends TestCase
{
    use PostsAgainstTheDefaultChart;

    #[Test]
    public function itIsRecordedUnderItsPermanentWireName(): void
    {
        self::assertSame('principal_remittance', new PrincipalRemittance()->wireName());
    }

    #[Test]
    public function itRunsForward(): void
    {
        self::assertSame(Direction::Forward, new PrincipalRemittance()->direction());
    }

    #[Test]
    public function itPaysThePrincipalOutOfTheRoutedBank(): void
    {
        $posted = self::posted(self::context(
            new PrincipalRemittance(),
            'acme_principal',
            chart: new AgencyChartOfAccounts(),
        ));

        self::assertSame('principal_creditor:acme_principal', $posted->debit->code);
        self::assertSame('held_money_bank:default', $posted->credit->code);
    }

    #[Test]
    public function itRefusesAChartWithNoPrincipalAccount(): void
    {
        $this->expectException(UnsupportedTransactionType::class);
        $this->expectExceptionMessage('needs a chart with a principal account');

        new PrincipalRemittance()->forwardPair(self::context(new PrincipalRemittance(), 'acme_principal'));
    }
}
