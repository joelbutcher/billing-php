<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\HoldingBasis;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\TransferFromOperating;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\TransferToOperating;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\BasisPerProvider;
use JoelButcher\Billing\Core\Ledger\DefaultPostingPolicy;
use JoelButcher\Billing\Core\Ledger\OperatingTransferTransactionFactory;
use JoelButcher\Billing\Core\Ledger\SegregatedAgencyChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\SingleBank;
use JoelButcher\Ledger\Contracts\TransactionId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(OperatingTransferTransactionFactory::class)]
final class OperatingTransferTransactionFactoryTest extends TestCase
{
    #[Test]
    public function itBuildsAWithdrawalIntoTheOperatingAccount(): void
    {
        $transaction = OperatingTransferTransactionFactory::toOperating(
            TransactionId::fromString('txn-wd-1'),
            Provider::fromString('acme'),
            Money::of('1.70', 'GBP'),
            'commission',
            'wd_2026_11_26',
            Instant::of(1_750_000_000),
        );

        self::assertSame('txn-wd-1', $transaction->id->value);
        self::assertInstanceOf(TransferToOperating::class, $transaction->type);
        self::assertTrue($transaction->money->isEqualTo(Money::of('1.70', 'GBP')));
        self::assertSame('acme', $transaction->externalRef->provider->value);
        self::assertSame('commission', $transaction->externalRef->type);
        self::assertSame('wd_2026_11_26', $transaction->externalRef->id);
        self::assertSame(ProvenanceType::Manual->value, $transaction->provenance->type);
        self::assertSame('wd_2026_11_26', $transaction->provenance->reference);
        self::assertTrue($transaction->occurredAt->isEqualTo(Instant::of(1_750_000_000)));
        self::assertSame([], $transaction->taxes);
    }

    #[Test]
    public function itBuildsAFundingFromTheOperatingAccount(): void
    {
        $transaction = OperatingTransferTransactionFactory::fromOperating(
            TransactionId::fromString('txn-fund-1'),
            Provider::fromString('stripe'),
            Money::of('0.35', 'GBP'),
            'gateway_fee_shortfall',
            'fund_2026_11_26',
            Instant::of(1_750_000_100),
        );

        self::assertSame('txn-fund-1', $transaction->id->value);
        self::assertInstanceOf(TransferFromOperating::class, $transaction->type);
        self::assertTrue($transaction->money->isEqualTo(Money::of('0.35', 'GBP')));
        self::assertSame('stripe', $transaction->externalRef->provider->value);
        self::assertSame('gateway_fee_shortfall', $transaction->externalRef->type);
        self::assertSame('fund_2026_11_26', $transaction->externalRef->id);
        self::assertSame(ProvenanceType::Manual->value, $transaction->provenance->type);
        self::assertSame('fund_2026_11_26', $transaction->provenance->reference);
        self::assertTrue($transaction->occurredAt->isEqualTo(Instant::of(1_750_000_100)));
        self::assertSame([], $transaction->taxes);
    }

    #[Test]
    public function aTransferNeedsAReason(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An external reference type cannot be empty.');

        OperatingTransferTransactionFactory::toOperating(
            TransactionId::fromString('txn-wd-1'),
            Provider::fromString('acme'),
            Money::of('1.70', 'GBP'),
            '',
            'wd_1',
            Instant::of(1_750_000_000),
        );
    }

    #[Test]
    public function aTransferNeedsAReference(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An external reference id cannot be empty.');

        OperatingTransferTransactionFactory::fromOperating(
            TransactionId::fromString('txn-fund-1'),
            Provider::fromString('stripe'),
            Money::of('0.35', 'GBP'),
            'shortfall',
            '',
            Instant::of(1_750_000_000),
        );
    }

    #[Test]
    public function theCounterpartyDecidesWhichHeldAccountTheTransferTouches(): void
    {
        $policy = new DefaultPostingPolicy(new SingleBank('gbp'));
        $chart = new SegregatedAgencyChartOfAccounts(
            new BasisPerProvider()
                ->route('stripe', HoldingBasis::Customers)
                ->route('acme', HoldingBasis::Principal),
        );

        $commission = $policy->post(
            OperatingTransferTransactionFactory::toOperating(
                TransactionId::fromString('txn-wd-1'),
                Provider::fromString('acme'),
                Money::of('1.70', 'GBP'),
                'commission',
                'wd_1',
                Instant::of(1_750_000_000),
            ),
            $chart,
        );
        $shortfall = $policy->post(
            OperatingTransferTransactionFactory::fromOperating(
                TransactionId::fromString('txn-fund-1'),
                Provider::fromString('stripe'),
                Money::of('0.35', 'GBP'),
                'shortfall',
                'fund_1',
                Instant::of(1_750_000_000),
            ),
            $chart,
        );

        self::assertSame('operating_bank:gbp', $commission->lines->at(0)->account->code);
        self::assertSame('principal_money_bank:gbp', $commission->lines->at(1)->account->code);
        self::assertSame('customer_money_bank:gbp', $shortfall->lines->at(0)->account->code);
        self::assertTrue($shortfall->lines->at(0)->isDebit());
        self::assertSame('operating_bank:gbp', $shortfall->lines->at(1)->account->code);
    }
}
