<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ledger\AccountingPeriod;
use JoelButcher\Billing\Contracts\Ledger\AccountReference;
use JoelButcher\Billing\Contracts\Ledger\AccountType;
use JoelButcher\Billing\Contracts\Ledger\ClosedAccountingPeriod;
use JoelButcher\Billing\Contracts\Ledger\JournalEntry;
use JoelButcher\Billing\Contracts\Ledger\JournalLine;
use JoelButcher\Billing\Contracts\Ledger\JournalSource;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\AdditionalCharge;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Charge;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\CreditNote;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\LedgerPostingRules;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Collection\Vector;

#[CoversClass(LedgerPostingRules::class)]
final class LedgerPostingRulesTest extends TestCase
{
    // --- the accounting period ---

    #[Test]
    public function anUnclosedLedgerRefusesNothing(): void
    {
        self::assertNull(LedgerPostingRules::periodRefusal(Instant::of(1), null));
    }

    #[Test]
    public function anEntryDatedBeforeTheCloseBoundaryIsRefused(): void
    {
        $refusal = LedgerPostingRules::periodRefusal(Instant::of(1_767_225_599), Instant::of(1_767_225_600));

        self::assertInstanceOf(ClosedAccountingPeriod::class, $refusal);
        self::assertSame(
            'The ledger is closed through 2026-01-01T00:00Z and cannot accept an entry dated 2025-12-31T23:59:59Z.',
            $refusal->message(),
        );
    }

    #[Test]
    public function anEntryDatedAtTheCloseBoundaryIsAccepted(): void
    {
        // Exclusive boundary: the first instant of the new period is postable.
        self::assertNull(LedgerPostingRules::periodRefusal(Instant::of(1_767_225_600), Instant::of(1_767_225_600)));
    }

    #[Test]
    public function theFirstCloseOnALedgerAlwaysMovesForward(): void
    {
        LedgerPostingRules::assertCloseMovesForward(new AccountingPeriod('2025-12', Instant::of(1_767_225_600)), null);
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function aLaterCloseMovesTheBoundaryForward(): void
    {
        LedgerPostingRules::assertCloseMovesForward(
            new AccountingPeriod('2026-01', Instant::of(1_769_904_000)),
            Instant::of(1_767_225_600),
        );
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function aCloseThatDoesNotMoveTheBoundaryIsRefused(): void
    {
        // Still a throw: nothing "arrives late" here. Someone issued the same
        // administrative command twice, which is a mistake in the caller.
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage(
            'The ledger is already closed through 2026-01-01T00:00Z; a close must move forward.',
        );

        LedgerPostingRules::assertCloseMovesForward(
            new AccountingPeriod('2025-12', Instant::of(1_767_225_600)),
            Instant::of(1_767_225_600),
        );
    }

    #[Test]
    public function aCloseThatWouldMoveTheBoundaryBackwardsIsRefused(): void
    {
        $this->expectException(LogicException::class);

        LedgerPostingRules::assertCloseMovesForward(
            new AccountingPeriod('2025-11', Instant::of(1_764_547_200)),
            Instant::of(1_767_225_600),
        );
    }

    #[Test]
    public function assertPostsTransactionPassesForAMatchingEntry(): void
    {
        LedgerPostingRules::assertPostsTransaction($this->transaction(), $this->entry(
            JournalSource::fromTransaction(TransactionId::fromString('txn-1')),
            [
                JournalLine::debit($this->receivable(), Money::of('42.00', 'GBP')),
                JournalLine::credit($this->revenue(), Money::of('42.00', 'GBP')),
            ],
        ));
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function assertPostsTransactionThrowsWhenTheEntryBelongsToAnotherTransaction(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The journal entry does not belong to the transaction being recorded.');

        LedgerPostingRules::assertPostsTransaction($this->transaction(), $this->entry(
            JournalSource::fromTransaction(TransactionId::fromString('txn-2')),
            [
                JournalLine::debit($this->receivable(), Money::of('42.00', 'GBP')),
                JournalLine::credit($this->revenue(), Money::of('42.00', 'GBP')),
            ],
        ));
    }

    #[Test]
    public function assertPostsTransactionThrowsWhenTheTimestampDiffers(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The journal entry timestamp does not match the transaction.');

        LedgerPostingRules::assertPostsTransaction($this->transaction(), $this->entry(
            JournalSource::fromTransaction(TransactionId::fromString('txn-1')),
            [
                JournalLine::debit($this->receivable(), Money::of('42.00', 'GBP')),
                JournalLine::credit($this->revenue(), Money::of('42.00', 'GBP')),
            ],
            Instant::of(1_750_000_001),
        ));
    }

    #[Test]
    public function assertPostsTransactionThrowsWhenALinePostsAnotherCurrency(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The journal entry posts a currency other than the transaction currency.');

        // A multi-currency entry that balances independently per currency, so it is a
        // valid JournalEntry, but its USD lines are alien to the GBP transaction.
        LedgerPostingRules::assertPostsTransaction($this->transaction(), $this->entry(
            JournalSource::fromTransaction(TransactionId::fromString('txn-1')),
            [
                JournalLine::debit($this->receivable(), Money::of('42.00', 'GBP')),
                JournalLine::credit($this->revenue(), Money::of('42.00', 'GBP')),
                JournalLine::debit($this->receivable(), Money::of('10.00', 'USD')),
                JournalLine::credit($this->revenue(), Money::of('10.00', 'USD')),
            ],
        ));
    }

    #[Test]
    public function assertPostsTransactionThrowsWhenTheDebitTotalDoesNotMatchTheAmount(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The journal entry total does not match the transaction amount.');

        // Balances internally (50 = 50) but the transaction is only 42.00.
        LedgerPostingRules::assertPostsTransaction($this->transaction(), $this->entry(
            JournalSource::fromTransaction(TransactionId::fromString('txn-1')),
            [
                JournalLine::debit($this->receivable(), Money::of('50.00', 'GBP')),
                JournalLine::credit($this->revenue(), Money::of('50.00', 'GBP')),
            ],
        ));
    }

    #[Test]
    public function assertPostsTransactionAcceptsAnAmountSplitAcrossSeveralLinesOnEachSide(): void
    {
        // A fee-netted posting: 42.00 receivable debited as 40.00 + 2.00, credited as 30.00 + 12.00.
        LedgerPostingRules::assertPostsTransaction($this->transaction(), $this->entry(
            JournalSource::fromTransaction(TransactionId::fromString('txn-1')),
            [
                JournalLine::debit($this->receivable(), Money::of('40.00', 'GBP')),
                JournalLine::debit($this->receivable(), Money::of('2.00', 'GBP')),
                JournalLine::credit($this->revenue(), Money::of('30.00', 'GBP')),
                JournalLine::credit($this->revenue(), Money::of('12.00', 'GBP')),
            ],
        ));
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function assertPostsTransactionThrowsWhenTheEntryPostsLessThanTheAmount(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The journal entry total does not match the transaction amount.');

        // Balances internally (21 = 21) but the transaction is 42.00.
        LedgerPostingRules::assertPostsTransaction($this->transaction(), $this->entry(
            JournalSource::fromTransaction(TransactionId::fromString('txn-1')),
            [
                JournalLine::debit($this->receivable(), Money::of('21.00', 'GBP')),
                JournalLine::credit($this->revenue(), Money::of('21.00', 'GBP')),
            ],
        ));
    }

    // --- a taxed charge ---

    #[Test]
    public function aTaxedChargePostsItsGrossOnEachSide(): void
    {
        // Every code on a charge is positive, so the tax is credited to its liability
        // inside the same 120.00 the receivable is debited: neither side grows.
        LedgerPostingRules::assertPostsTransaction(
            new Transaction(
                TransactionId::fromString('txn-1'),
                new AdditionalCharge(),
                Money::of('120.00', 'GBP'),
                new ExternalRef(Provider::fromString('internal'), 'charge', 'ch_1'),
                new Provenance(ProvenanceType::Manual, 'ch_1'),
                Instant::of(1_750_000_000),
                [new TaxTotal('VAT_STD', Money::of('20.00', 'GBP'))],
            ),
            $this->entry(JournalSource::fromTransaction(TransactionId::fromString('txn-1')), [
                JournalLine::debit($this->receivable(), Money::of('120.00', 'GBP')),
                JournalLine::credit($this->revenue(), Money::of('100.00', 'GBP')),
                JournalLine::credit($this->taxLiability('VAT_STD'), Money::of('20.00', 'GBP')),
            ]),
        );
        $this->expectNotToPerformAssertions();
    }

    // --- a taxed supply reversal ---

    #[Test]
    public function aTaxedCreditPostsItsGrossOnEachSideWhenEveryCodeIsRelieved(): void
    {
        // The positive code comes out of the liability instead of the income side,
        // inside the same 120.00: neither side grows.
        LedgerPostingRules::assertPostsTransaction(
            $this->taxedCredit('120.00', [new TaxTotal('VAT_STD', Money::of('20.00', 'GBP'))]),
            $this->entry(JournalSource::fromTransaction(TransactionId::fromString('txn-1')), [
                JournalLine::debit($this->creditNotes(), Money::of('100.00', 'GBP')),
                JournalLine::debit($this->taxLiability('VAT_STD'), Money::of('20.00', 'GBP')),
                JournalLine::credit($this->customerBalance(), Money::of('120.00', 'GBP')),
            ]),
        );
        $this->expectNotToPerformAssertions();
    }

    /**
     * The disposal of a netted credit that outweighed a reduced-rate charge: the
     * charge's 2.38 of output tax is still owed, so it is credited to its
     * liability beside the 70.00 credited to the customer, and each side moves
     * 72.38. Requiring only the gross refused the one honest posting of it.
     */
    #[Test]
    public function aTaxedCreditThatStillOwesACodeMovesThatTaxOnEachSideBesideItsGross(): void
    {
        LedgerPostingRules::assertPostsTransaction($this->mixedCredit(), $this->entry(
            JournalSource::fromTransaction(TransactionId::fromString('txn-1')),
            [
                JournalLine::debit($this->creditNotes(), Money::of('52.38', 'GBP')),
                JournalLine::debit($this->taxLiability('VAT_STD'), Money::of('20.00', 'GBP')),
                JournalLine::credit($this->taxLiability('VAT_RED'), Money::of('2.38', 'GBP')),
                JournalLine::credit($this->customerBalance(), Money::of('70.00', 'GBP')),
            ],
        ));
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function aTaxedCreditThatStillOwesACodeCannotBePostedAsItsGrossAlone(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The journal entry total does not match the transaction amount.');

        // Balanced and for the right gross, but it drops the 2.38 the fact says is
        // still owed — the flat posting a policy ignoring the breakdown would build.
        LedgerPostingRules::assertPostsTransaction($this->mixedCredit(), $this->entry(
            JournalSource::fromTransaction(TransactionId::fromString('txn-1')),
            [
                JournalLine::debit($this->creditNotes(), Money::of('70.00', 'GBP')),
                JournalLine::credit($this->customerBalance(), Money::of('70.00', 'GBP')),
            ],
        ));
    }

    #[Test]
    public function aTaxedCreditCannotPostTheTaxItRelievesAsTaxItOwes(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The journal entry total does not match the transaction amount.');

        // Each side moves 90.00 — the gross plus the *relieved* 20.00 — which is what
        // counting every code's magnitude, rather than only the owed ones, would admit.
        LedgerPostingRules::assertPostsTransaction($this->mixedCredit(), $this->entry(
            JournalSource::fromTransaction(TransactionId::fromString('txn-1')),
            [
                JournalLine::debit($this->creditNotes(), Money::of('90.00', 'GBP')),
                JournalLine::credit($this->taxLiability('VAT_STD'), Money::of('20.00', 'GBP')),
                JournalLine::credit($this->customerBalance(), Money::of('70.00', 'GBP')),
            ],
        ));
    }

    #[Test]
    public function assertBacksEventSourcePassesForAMatchingEventSource(): void
    {
        $source = JournalSource::fromEvent('billing.order.placed:order-1');

        LedgerPostingRules::assertBacksEventSource($source, $this->entry($source, [
            JournalLine::debit($this->receivable(), Money::of('42.00', 'GBP')),
            JournalLine::credit($this->revenue(), Money::of('42.00', 'GBP')),
        ]));
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function assertBacksEventSourceThrowsForATransactionSource(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Transaction-backed entries must be recorded through recordTransaction().');

        $source = JournalSource::fromTransaction(TransactionId::fromString('txn-1'));

        LedgerPostingRules::assertBacksEventSource($source, $this->entry($source, [
            JournalLine::debit($this->receivable(), Money::of('42.00', 'GBP')),
            JournalLine::credit($this->revenue(), Money::of('42.00', 'GBP')),
        ]));
    }

    #[Test]
    public function assertBacksEventSourceThrowsWhenTheEntryBelongsToAnotherSource(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('The journal entry does not belong to the supplied source.');

        LedgerPostingRules::assertBacksEventSource(
            JournalSource::fromEvent('billing.order.placed:order-1'),
            $this->entry(JournalSource::fromEvent('billing.order.placed:order-2'), [
                JournalLine::debit($this->receivable(), Money::of('42.00', 'GBP')),
                JournalLine::credit($this->revenue(), Money::of('42.00', 'GBP')),
            ]),
        );
    }

    private function transaction(): Transaction
    {
        return new Transaction(
            TransactionId::fromString('txn-1'),
            new Charge(),
            Money::of('42.00', 'GBP'),
            new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1'),
            new Provenance(ProvenanceType::Payment, 'pay_1'),
            Instant::of(1_750_000_000),
        );
    }

    /** 70.00 of credit relieving 20.00 of VAT_STD and still owing 2.38 of VAT_RED. */
    private function mixedCredit(): Transaction
    {
        return $this->taxedCredit('70.00', [
            new TaxTotal('VAT_STD', Money::of('20.00', 'GBP')),
            new TaxTotal('VAT_RED', Money::of('-2.38', 'GBP')),
        ]);
    }

    /**
     * @param non-empty-string $amount
     * @param list<TaxTotal> $taxes
     */
    private function taxedCredit(string $amount, array $taxes): Transaction
    {
        return new Transaction(
            TransactionId::fromString('txn-1'),
            new CreditNote(),
            Money::of($amount, 'GBP'),
            new ExternalRef(Provider::fromString('internal'), 'credit', 'cr_1'),
            new Provenance(ProvenanceType::CustomerBalance, 'cbal_1'),
            Instant::of(1_750_000_000),
            $taxes,
        );
    }

    /**
     * @param list<JournalLine> $lines
     */
    private function entry(JournalSource $source, array $lines, ?Instant $occurredAt = null): JournalEntry
    {
        return JournalEntry::of($source, $occurredAt ?? Instant::of(1_750_000_000), new Vector($lines));
    }

    private function receivable(): AccountReference
    {
        return new AccountReference(AccountType::Asset, 'accounts_receivable');
    }

    private function revenue(): AccountReference
    {
        return new AccountReference(AccountType::Income, 'revenue');
    }

    private function creditNotes(): AccountReference
    {
        return new AccountReference(AccountType::ContraIncome, 'credit_notes');
    }

    private function taxLiability(string $code): AccountReference
    {
        return new AccountReference(AccountType::Liability, "tax_liability:{$code}");
    }

    private function customerBalance(): AccountReference
    {
        return new AccountReference(AccountType::Liability, 'customer_balance:internal');
    }
}
