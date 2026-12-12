<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger\TransactionTypes;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ledger\Direction;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\BalancePayout;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(BalancePayout::class)]
final class BalancePayoutTest extends TestCase
{
    use PostsAgainstTheDefaultChart;

    #[Test]
    public function itIsRecordedUnderItsPermanentWireName(): void
    {
        self::assertSame('balance_payout', new BalancePayout()->wireName());
    }

    #[Test]
    public function itRunsForward(): void
    {
        self::assertSame(Direction::Forward, new BalancePayout()->direction());
    }

    #[Test]
    public function itSettlesTheDebtToTheCustomerOutOfWhatTheGatewayHolds(): void
    {
        $context = self::context(new BalancePayout(), provider: 'adyen', residency: 'gateway:stripe');

        $declared = new BalancePayout()->forwardPair($context);
        $posted = self::posted($context);

        self::assertSame('customer_balance:gateway:stripe', $declared->debit->code);
        self::assertSame('gateway_clearing:adyen', $declared->credit->code);
        self::assertSame('customer_balance:gateway:stripe', $posted->debit->code);
        self::assertSame('gateway_clearing:adyen', $posted->credit->code);
    }

    #[Test]
    public function itRepaysADebtSoItCannotCarryTax(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('A balance_payout transaction cannot carry tax');

        new Transaction(
            TransactionId::fromString('txn-1'),
            new BalancePayout(),
            Money::of('16.00', 'GBP'),
            new ExternalRef(Provider::fromString('stripe'), 'refund', 're_1'),
            new Provenance(ProvenanceType::CustomerBalance, 'balance-1'),
            Instant::of(1_750_000_000),
            [new TaxTotal('vat', Money::of('2.67', 'GBP'))],
        );
    }
}
