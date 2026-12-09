<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\CustomerBalance;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\CreditNote;
use JoelButcher\Billing\Contracts\Ordering\OrderTotals;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\CustomerBalance\CreditNoteTransactionFactory;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\DefaultPostingPolicy;
use JoelButcher\Billing\Core\Ordering\Event\OrderNettedToCredit;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(CreditNoteTransactionFactory::class)]
final class CreditNoteTransactionFactoryTest extends TestCase
{
    #[Test]
    public function aNettedCreditBecomesACreditNoteOnTheBalance(): void
    {
        $transaction = $this->disposed(new OrderTotals(Money::of('120.00', 'GBP'), []));

        self::assertTrue($transaction->id->equals(TransactionId::fromString('txn-credit')));
        self::assertInstanceOf(CreditNote::class, $transaction->type);
        self::assertTrue($transaction->money->isEqualTo(Money::of('120.00', 'GBP')));
        self::assertTrue($transaction->externalRef->equals($this->reference()));
        self::assertTrue($transaction->provenance->equals(new Provenance(ProvenanceType::CustomerBalance, 'cbal-1')));
        self::assertTrue($transaction->occurredAt->isEqualTo(Instant::of(1_750_000_000)));
    }

    /**
     * The event's per-code tax rides onto the fact, signs and order intact, so
     * the credit relieves exactly the tax the netted document carried away.
     */
    #[Test]
    public function theCreditCarriesTheTaxTheEventCarried(): void
    {
        $transaction = $this->disposed(new OrderTotals(Money::of('20.00', 'GBP'), [
            new TaxTotal('VAT_STD', Money::of('4.00', 'GBP')),
            new TaxTotal('VAT_RED', Money::of('-1.00', 'GBP')),
        ]));

        self::assertCount(2, $transaction->taxes);
        self::assertSame('VAT_STD', $transaction->taxes[0]->code);
        self::assertTrue($transaction->taxes[0]->amount->isEqualTo(Money::of('4.00', 'GBP')));
        self::assertSame('VAT_RED', $transaction->taxes[1]->code);
        self::assertTrue($transaction->taxes[1]->amount->isEqualTo(Money::of('-1.00', 'GBP')));
    }

    /**
     * End to end through the default posting policy: the net stays in
     * `credit_notes` and the tax comes out of the liability it was owed under.
     */
    #[Test]
    public function postedByDefaultTheCreditRelievesItsTax(): void
    {
        $transaction = $this->disposed(new OrderTotals(Money::of('120.00', 'GBP'), [
            new TaxTotal('VAT_STD', Money::of('20.00', 'GBP')),
        ]));

        $lines = new DefaultPostingPolicy()->post($transaction, new DefaultChartOfAccounts())->lines;

        self::assertCount(3, $lines);
        self::assertTrue($lines->at(0)->isDebit());
        self::assertSame('credit_notes', $lines->at(0)->account->code);
        self::assertTrue($lines->at(0)->amount->isEqualTo(Money::of('100.00', 'GBP')));
        self::assertTrue($lines->at(1)->isDebit());
        self::assertSame('tax_liability:VAT_STD', $lines->at(1)->account->code);
        self::assertTrue($lines->at(1)->amount->isEqualTo(Money::of('20.00', 'GBP')));
        self::assertTrue($lines->at(2)->isCredit());
        self::assertSame('customer_balance:internal', $lines->at(2)->account->code);
        self::assertTrue($lines->at(2)->amount->isEqualTo(Money::of('120.00', 'GBP')));
    }

    /** Untaxed, or already relieved by its placement entry: nothing to carry. */
    #[Test]
    public function anUntaxedCreditCarriesNoBreakdown(): void
    {
        self::assertSame([], $this->disposed(new OrderTotals(Money::of('10.00', 'GBP'), []))->taxes);
    }

    private function disposed(OrderTotals $credit): Transaction
    {
        return CreditNoteTransactionFactory::forNettedCredit(
            new OrderNettedToCredit($credit),
            CustomerBalanceId::fromString('cbal-1'),
            $this->reference(),
            TransactionId::fromString('txn-credit'),
            Instant::of(1_750_000_000),
        );
    }

    private function reference(): ExternalRef
    {
        return new ExternalRef(Provider::fromString('stripe'), 'balance', 'bal-1');
    }
}
