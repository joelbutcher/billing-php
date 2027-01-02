<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\AdditionalCharge;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\CreditNote;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Ledger\Contracts\AccountReference;
use JoelButcher\Ledger\Contracts\AccountType;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalLine;
use JoelButcher\Ledger\Contracts\JournalSource;
use JoelButcher\Ledger\Contracts\Provenance;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Core\LedgerPostingRules;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Collection\Vector;
use Psl\Exception\InvariantViolationException;

/**
 * Billing's taxed facts against the ledger's posting rule. The ledger requires a
 * transaction-backed entry to move twice {@see Transaction::amountPerSide()};
 * these pin what that is for each kind of tax breakdown, through the rule itself.
 */
#[CoversClass(Transaction::class)]
final class TaxedTransactionPostingTest extends TestCase
{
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
        $this->expectException(InvariantViolationException::class);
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
        $this->expectException(InvariantViolationException::class);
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
