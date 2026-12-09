<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderSettlement;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\DefaultPostingPolicy;
use JoelButcher\Billing\Core\Ledger\LenderSettlementTransactionFactory;
use JoelButcher\Billing\Core\Ledger\SingleBank;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(LenderSettlementTransactionFactory::class)]
final class LenderSettlementTransactionFactoryTest extends TestCase
{
    #[Test]
    public function itBuildsASettlementFromTheLender(): void
    {
        $transaction = LenderSettlementTransactionFactory::forSettlement(
            TransactionId::fromString('txn-settle-1'),
            Provider::fromString('acme_lender'),
            Money::of('970.00', 'GBP'),
            'STMT-2026-11',
            Instant::of(1_750_000_000),
        );

        self::assertSame('txn-settle-1', $transaction->id->value);
        self::assertInstanceOf(LenderSettlement::class, $transaction->type);
        self::assertTrue($transaction->money->isEqualTo(Money::of('970.00', 'GBP')));
        self::assertSame('acme_lender', $transaction->externalRef->provider->value);
        self::assertSame('lender_settlement', $transaction->externalRef->type);
        self::assertSame('STMT-2026-11', $transaction->externalRef->id);
        self::assertSame(ProvenanceType::Manual, $transaction->provenance->type);
        self::assertSame('STMT-2026-11', $transaction->provenance->reference);
        self::assertTrue($transaction->occurredAt->isEqualTo(Instant::of(1_750_000_000)));
        self::assertSame([], $transaction->taxes);
    }

    #[Test]
    public function itPostsTheReceiptIntoTheRoutedBankOutOfTheLendersClearing(): void
    {
        $transaction = LenderSettlementTransactionFactory::forSettlement(
            TransactionId::fromString('txn-settle-1'),
            Provider::fromString('acme_lender'),
            Money::of('970.00', 'GBP'),
            'STMT-2026-11',
            Instant::of(1_750_000_000),
        );

        $entry = new DefaultPostingPolicy(new SingleBank('acme_bank_gbp'))->post(
            $transaction,
            new DefaultChartOfAccounts(),
        );
        $lines = [];

        foreach ($entry->lines as $line) {
            $lines[] = [$line->account->code, $line->isDebit(), (string) $line->amount->getAmount()];
        }

        self::assertSame(
            [
                ['bank:acme_bank_gbp',          true,  '970.00'],
                ['lender_clearing:acme_lender', false, '970.00'],
            ],
            $lines,
        );
    }

    #[Test]
    public function itRefusesASettlementOfNothing(): void
    {
        $this->expectException(InvalidArgumentException::class);

        LenderSettlementTransactionFactory::forSettlement(
            TransactionId::fromString('txn-settle-1'),
            Provider::fromString('acme_lender'),
            Money::zero('GBP'),
            'STMT-2026-11',
            Instant::of(1_750_000_000),
        );
    }

    #[Test]
    public function itRefusesASettlementWithNoStatementReference(): void
    {
        $this->expectException(InvalidArgumentException::class);

        LenderSettlementTransactionFactory::forSettlement(
            TransactionId::fromString('txn-settle-1'),
            Provider::fromString('acme_lender'),
            Money::of('970.00', 'GBP'),
            '',
            Instant::of(1_750_000_000),
        );
    }
}
