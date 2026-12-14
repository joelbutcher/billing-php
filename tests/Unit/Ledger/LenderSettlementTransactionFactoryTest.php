<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderPayment;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderSettlement;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\DefaultPostingPolicy;
use JoelButcher\Billing\Core\Ledger\LenderSettlementTransactionFactory;
use JoelButcher\Billing\Core\Ledger\SingleBank;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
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

    #[Test]
    public function aSettlementTakesAGivenProvenance(): void
    {
        $provenance = new Provenance(ProvenanceType::LenderStatement, 'lst_1');

        $transaction = LenderSettlementTransactionFactory::forSettlement(
            TransactionId::fromString('txn-settle-1'),
            Provider::fromString('acme_lender'),
            Money::of('970.00', 'GBP'),
            'STMT-2026-11',
            Instant::of(1_750_000_000),
            $provenance,
        );

        self::assertSame($provenance, $transaction->provenance);
    }

    #[Test]
    public function aPaymentTakesAGivenProvenance(): void
    {
        $provenance = new Provenance(ProvenanceType::LenderStatement, 'lst_1');

        $transaction = LenderSettlementTransactionFactory::forPayment(
            TransactionId::fromString('txn-pay-1'),
            Provider::fromString('acme_lender'),
            Money::of('600.00', 'GBP'),
            'STMT-2026-11',
            Instant::of(1_750_000_000),
            $provenance,
        );

        self::assertSame($provenance, $transaction->provenance);
    }

    #[Test]
    public function aPaymentPostsFromLenderClearingToTheBank(): void
    {
        $transaction = LenderSettlementTransactionFactory::forPayment(
            TransactionId::fromString('txn-pay-1'),
            Provider::fromString('acme_lender'),
            Money::of('600.00', 'GBP'),
            'STMT-2026-11',
            Instant::of(1_750_000_000),
        );

        self::assertSame('txn-pay-1', $transaction->id->value);
        self::assertInstanceOf(LenderPayment::class, $transaction->type);
        self::assertTrue($transaction->money->isEqualTo(Money::of('600.00', 'GBP')));
        self::assertSame('acme_lender', $transaction->externalRef->provider->value);
        self::assertSame('lender_payment', $transaction->externalRef->type);
        self::assertSame('STMT-2026-11', $transaction->externalRef->id);
        self::assertSame(ProvenanceType::Manual, $transaction->provenance->type);
        self::assertSame('STMT-2026-11', $transaction->provenance->reference);
        self::assertTrue($transaction->occurredAt->isEqualTo(Instant::of(1_750_000_000)));
        self::assertSame([], $transaction->taxes);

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
                ['lender_clearing:acme_lender', true,  '600.00'],
                ['bank:acme_bank_gbp',          false, '600.00'],
            ],
            $lines,
        );
    }

    /**
     * Straight to the factory, bypassing {@see \JoelButcher\Billing\Core\Ledger\LenderStatementNet}: a payment
     * of nothing, or a negative one, must be refused rather than posted backwards.
     */
    #[Test]
    #[DataProvider('amountsThatAreNotAPayment')]
    public function aPaymentMustBePositive(string $amount): void
    {
        $this->expectException(InvalidArgumentException::class);

        LenderSettlementTransactionFactory::forPayment(
            TransactionId::fromString('txn-pay-1'),
            Provider::fromString('acme_lender'),
            Money::of($amount, 'GBP'),
            'STMT-2026-11',
            Instant::of(1_750_000_000),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function amountsThatAreNotAPayment(): iterable
    {
        yield 'zero' => ['0.00'];
        yield 'negative' => ['-1.00'];
    }

    #[Test]
    public function aPaymentNeedsAStatementReference(): void
    {
        $this->expectException(InvalidArgumentException::class);

        LenderSettlementTransactionFactory::forPayment(
            TransactionId::fromString('txn-pay-1'),
            Provider::fromString('acme_lender'),
            Money::of('600.00', 'GBP'),
            '',
            Instant::of(1_750_000_000),
        );
    }
}
