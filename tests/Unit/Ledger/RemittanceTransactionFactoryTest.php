<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\PrincipalRemittance;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\PrincipalTaxRemittance;
use JoelButcher\Billing\Contracts\Settlement\ReconciliationFacts;
use JoelButcher\Billing\Contracts\Settlement\SettlementId;
use JoelButcher\Billing\Contracts\Settlement\SettlementLine;
use JoelButcher\Billing\Contracts\Settlement\SettlementLineType;
use JoelButcher\Billing\Contracts\Settlement\SettlementReport;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\AgencyChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\DefaultPostingPolicy;
use JoelButcher\Billing\Core\Ledger\RemittanceTransactionFactory;
use JoelButcher\Billing\Core\Settlement\SettlementReconciliation;
use JoelButcher\Billing\Testing\InMemory\SequentialIdGenerator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Vec;

#[CoversClass(RemittanceTransactionFactory::class)]
final class RemittanceTransactionFactoryTest extends TestCase
{
    #[Test]
    public function itBuildsARemittanceToThePrincipal(): void
    {
        $transaction = RemittanceTransactionFactory::forPrincipal(
            TransactionId::fromString('txn-remit-1'),
            Provider::fromString('acme_principal'),
            Money::of('6.60', 'GBP'),
            'pay_2026_11',
            Instant::of(1_750_000_000),
        );

        self::assertSame('txn-remit-1', $transaction->id->value);
        self::assertInstanceOf(PrincipalRemittance::class, $transaction->type);
        self::assertTrue($transaction->money->isEqualTo(Money::of('6.60', 'GBP')));
        self::assertSame('acme_principal', $transaction->externalRef->provider->value);
        self::assertSame('principal_remittance', $transaction->externalRef->type);
        self::assertSame('pay_2026_11', $transaction->externalRef->id);
        self::assertSame(ProvenanceType::Manual, $transaction->provenance->type);
        self::assertSame('pay_2026_11', $transaction->provenance->reference);
        self::assertTrue($transaction->occurredAt->isEqualTo(Instant::of(1_750_000_000)));
        self::assertSame([], $transaction->taxes);
    }

    #[Test]
    public function itBuildsThePassedThroughTaxUnderItsOwnReferenceToTheSamePayment(): void
    {
        $share = RemittanceTransactionFactory::forPrincipal(
            TransactionId::fromString('txn-remit-1'),
            Provider::fromString('acme'),
            Money::of('6.60', 'GBP'),
            'pay_2026_11',
            Instant::of(1_750_000_000),
        );
        $tax = RemittanceTransactionFactory::forPassedThroughTax(
            TransactionId::fromString('txn-remit-2'),
            Provider::fromString('acme'),
            Money::of('0.90', 'GBP'),
            'pay_2026_11',
            Instant::of(1_750_000_000),
        );

        self::assertSame('txn-remit-2', $tax->id->value);
        self::assertInstanceOf(PrincipalTaxRemittance::class, $tax->type);
        self::assertTrue($tax->money->isEqualTo(Money::of('0.90', 'GBP')));
        self::assertSame('acme', $tax->externalRef->provider->value);
        self::assertSame('principal_tax_remittance', $tax->externalRef->type);
        self::assertSame('pay_2026_11', $tax->externalRef->id);
        self::assertFalse($tax->externalRef->equals($share->externalRef));
        self::assertEquals($share->provenance, $tax->provenance);
        self::assertTrue($tax->occurredAt->isEqualTo(Instant::of(1_750_000_000)));
        self::assertSame([], $tax->taxes);
    }

    /**
     * Reconciliation matches a fact by its external reference and takes the first
     * match, so the two halves of one bank payment must not share one: a line
     * naming the share would otherwise be matched against the tax.
     */
    #[Test]
    public function reconciliationTellsTheShareFromTheTaxOfOnePayment(): void
    {
        $share = RemittanceTransactionFactory::forPrincipal(
            TransactionId::fromString('txn-remit-1'),
            Provider::fromString('acme'),
            Money::of('6.60', 'GBP'),
            'pay_2026_11',
            Instant::of(1_750_000_000),
        );
        $tax = RemittanceTransactionFactory::forPassedThroughTax(
            TransactionId::fromString('txn-remit-2'),
            Provider::fromString('acme'),
            Money::of('0.90', 'GBP'),
            'pay_2026_11',
            Instant::of(1_750_000_000),
        );

        $result = SettlementReconciliation::reconcile(
            SettlementId::fromString('settle-1'),
            new SettlementReport(
                Provider::fromString('acme'),
                new ExternalRef(Provider::fromString('acme'), 'payout', 'po_1'),
                Money::of('6.60', 'GBP'),
                Instant::of(1_750_000_000),
                new SettlementLine(
                    SettlementLineType::Charge,
                    $share->externalRef,
                    Money::of('6.60', 'GBP'),
                    Money::zero('GBP'),
                ),
            ),
            new SequentialIdGenerator(),
            ReconciliationFacts::of($tax, $share),
        );

        self::assertSame([], $result->discrepancies);
        self::assertSame(
            [$share->externalRef],
            Vec\map($result->matched, static fn(SettlementLine $line): ExternalRef => $line->reference),
        );
    }

    #[Test]
    public function thePassedThroughTaxPostsFromThePrincipalsTaxAccount(): void
    {
        $transaction = RemittanceTransactionFactory::forPassedThroughTax(
            TransactionId::fromString('txn-remit-2'),
            Provider::fromString('acme'),
            Money::of('0.90', 'GBP'),
            'pay_2026_11',
            Instant::of(1_750_000_000),
        );

        $entry = new DefaultPostingPolicy()->post($transaction, new AgencyChartOfAccounts());

        self::assertSame('principal_tax_creditor:acme', $entry->lines->at(0)->account->code);
        self::assertTrue($entry->lines->at(0)->isDebit());
        self::assertSame('held_money_bank:default', $entry->lines->at(1)->account->code);
        self::assertTrue($entry->lines->at(1)->amount->isEqualTo(Money::of('0.90', 'GBP')));
    }

    #[Test]
    public function itRefusesAZeroAmount(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A transaction amount must be strictly positive.');

        RemittanceTransactionFactory::forPrincipal(
            TransactionId::fromString('txn-remit-1'),
            Provider::fromString('acme_principal'),
            Money::zero('GBP'),
            'pay_2026_11',
            Instant::of(1_750_000_000),
        );
    }

    #[Test]
    public function itRefusesAnEmptyPaymentReference(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An external reference id cannot be empty.');

        RemittanceTransactionFactory::forPrincipal(
            TransactionId::fromString('txn-remit-1'),
            Provider::fromString('acme_principal'),
            Money::of('6.60', 'GBP'),
            '',
            Instant::of(1_750_000_000),
        );
    }

    #[Test]
    public function itPostsThroughTheDefaultPolicyOnTheAgencyChart(): void
    {
        $transaction = RemittanceTransactionFactory::forPrincipal(
            TransactionId::fromString('txn-remit-1'),
            Provider::fromString('acme_principal'),
            Money::of('6.60', 'GBP'),
            'pay_2026_11',
            Instant::of(1_750_000_000),
        );

        $entry = new DefaultPostingPolicy()->post($transaction, new AgencyChartOfAccounts());

        self::assertSame('principal_creditor:acme_principal', $entry->lines->at(0)->account->code);
        self::assertTrue($entry->lines->at(0)->isDebit());
        self::assertSame('held_money_bank:default', $entry->lines->at(1)->account->code);
        self::assertFalse($entry->lines->at(1)->isDebit());
        self::assertTrue($entry->lines->at(1)->amount->isEqualTo(Money::of('6.60', 'GBP')));
    }
}
