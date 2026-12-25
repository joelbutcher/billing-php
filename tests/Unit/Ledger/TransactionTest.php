<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use Brick\DateTime\Instant;
use Brick\Money\Context\CustomContext;
use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\AdditionalCharge;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Charge;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\CreditNote;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\GoodwillCredit;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\PriceReduction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Refund;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\RefundToBalance;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\WriteOff;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\WriteOffReversal;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Ledger\Contracts\Provenance;
use JoelButcher\Ledger\Contracts\TransactionId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(Transaction::class)]
final class TransactionTest extends TestCase
{
    private function ref(string $provider = 'stripe'): ExternalRef
    {
        return new ExternalRef(Provider::fromString($provider), 'charge', 'ch_1');
    }

    private function transaction(?Money $money = null): Transaction
    {
        return new Transaction(
            TransactionId::fromString('txn-1'),
            new Charge(),
            $money ?? Money::of('42.00', 'GBP'),
            $this->ref(),
            new Provenance(ProvenanceType::Payment, 'pay_1'),
            Instant::of(1_750_000_000),
        );
    }

    /**
     * @param non-empty-string $amount
     * @param list<TaxTotal> $taxes
     */
    private function taxed(TransactionType $type, string $amount, array $taxes): Transaction
    {
        return new Transaction(
            TransactionId::fromString('txn-1'),
            $type,
            Money::of($amount, 'GBP'),
            $this->ref(),
            new Provenance(ProvenanceType::CustomerBalance, 'cbal_1'),
            Instant::of(1_750_000_000),
            $taxes,
        );
    }

    #[Test]
    public function itExposesEveryFieldOfTheFact(): void
    {
        $transaction = $this->transaction();

        self::assertTrue($transaction->id->equals(TransactionId::fromString('txn-1')));
        self::assertInstanceOf(Charge::class, $transaction->type);
        self::assertTrue($transaction->money->isEqualTo(Money::of('42.00', 'GBP')));
        self::assertTrue($transaction->externalRef->equals($this->ref()));
        self::assertTrue($transaction->provenance->equals(new Provenance(ProvenanceType::Payment, 'pay_1')));
        self::assertTrue($transaction->occurredAt->isEqualTo(Instant::of(1_750_000_000)));
    }

    #[Test]
    public function itAnswersTheLedgersContractFromItsOwnFields(): void
    {
        $transaction = $this->transaction();

        self::assertSame($transaction->id, $transaction->id());
        self::assertSame($transaction->type, $transaction->type());
        self::assertSame($transaction->money, $transaction->money());
        self::assertSame($transaction->occurredAt, $transaction->occurredAt());
    }

    #[Test]
    public function anUntaxedFactMovesItsAmountOnEachSide(): void
    {
        self::assertTrue($this->transaction()->amountPerSide()->isEqualTo(Money::of('42.00', 'GBP')));
    }

    #[Test]
    public function taxTheFactRelievesSplitsItsAmountWithoutAddingToIt(): void
    {
        $credit = $this->taxed(new CreditNote(), '120.00', [
            new TaxTotal('VAT_STD', Money::of('20.00', 'GBP')),
            new TaxTotal('VAT_RED', Money::of('5.00', 'GBP')),
        ]);

        self::assertTrue($credit->amountPerSide()->isEqualTo(Money::of('120.00', 'GBP')));
    }

    #[Test]
    public function everyCodeTheFactStillOwesIsAddedToEachSide(): void
    {
        $credit = $this->taxed(new CreditNote(), '70.00', [
            new TaxTotal('VAT_STD', Money::of('20.00', 'GBP')),
            new TaxTotal('VAT_RED', Money::of('-2.38', 'GBP')),
            new TaxTotal('LEVY', Money::of('-0.62', 'GBP')),
        ]);

        self::assertTrue($credit->amountPerSide()->isEqualTo(Money::of('73.00', 'GBP')));
    }

    #[Test]
    public function itRejectsAZeroAmount(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->transaction(Money::zero('GBP'));
    }

    #[Test]
    public function itRejectsANegativeAmount(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->transaction(Money::of('-1.00', 'GBP'));
    }

    #[Test]
    public function aFactWithNoBreakdownMovesItsWholeAmountAsNet(): void
    {
        $transaction = $this->transaction();

        self::assertSame([], $transaction->taxes);
        self::assertTrue($transaction->taxTotal()->isEqualTo(Money::zero('GBP')));
        self::assertTrue($transaction->netOfTax()->isEqualTo(Money::of('42.00', 'GBP')));
    }

    /**
     * Brick refuses arithmetic between two contexts, so a zero built in the default one would make
     * every fact in a cash or custom context throw — the untaxed ones included, since the net is
     * always derived from the tax total.
     */
    #[Test]
    public function theTaxTotalIsInTheTransactionsOwnMoneyContext(): void
    {
        $context = new CustomContext(4);
        $untaxed = $this->transaction(Money::of('42.0000', 'GBP', $context));
        $taxed = new Transaction(
            TransactionId::fromString('txn-2'),
            new CreditNote(),
            Money::of('12.0000', 'GBP', $context),
            $this->ref(),
            new Provenance(ProvenanceType::CustomerBalance, 'cbal_1'),
            Instant::of(1_750_000_000),
            [new TaxTotal('VAT_STD', Money::of('2.0000', 'GBP', $context))],
        );

        self::assertEquals($context, $untaxed->taxTotal()->getContext());
        self::assertTrue($untaxed->taxTotal()->isZero());
        self::assertTrue($untaxed->netOfTax()->isEqualTo(Money::of('42.0000', 'GBP', $context)));
        self::assertTrue($taxed->taxTotal()->isEqualTo(Money::of('2.0000', 'GBP', $context)));
        self::assertTrue($taxed->netOfTax()->isEqualTo(Money::of('10.0000', 'GBP', $context)));
    }

    /**
     * @return iterable<string, array{TransactionType}>
     */
    public static function supplyReversals(): iterable
    {
        yield 'refund' => [new Refund()];
        yield 'refund to balance' => [new RefundToBalance()];
        yield 'credit note' => [new CreditNote()];
        yield 'price reduction' => [new PriceReduction()];
    }

    #[Test]
    #[DataProvider('supplyReversals')]
    public function aSupplyReversalCarriesItsTaxInsideItsAmount(TransactionType $type): void
    {
        $transaction = $this->taxed($type, '126.00', [
            new TaxTotal('VAT_STD', Money::of('20.00', 'GBP')),
            new TaxTotal('VAT_RED', Money::of('6.00', 'GBP')),
        ]);

        self::assertCount(2, $transaction->taxes);
        self::assertSame('VAT_STD', $transaction->taxes[0]->code);
        self::assertSame('VAT_RED', $transaction->taxes[1]->code);
        self::assertTrue($transaction->taxTotal()->isEqualTo(Money::of('26.00', 'GBP')));
        self::assertTrue($transaction->netOfTax()->isEqualTo(Money::of('100.00', 'GBP')));
    }

    /**
     * A netted credit can carry a code negative — a charge line's tax the credit
     * outweighed, still owed — so the breakdown is signed and the net may exceed
     * the gross.
     */
    #[Test]
    public function aCodeTheCreditStillOwesIsCarriedNegative(): void
    {
        $transaction = $this->taxed(new CreditNote(), '20.00', [
            new TaxTotal('VAT_STD', Money::of('4.00', 'GBP')),
            new TaxTotal('VAT_RED', Money::of('-6.00', 'GBP')),
        ]);

        self::assertTrue($transaction->taxTotal()->isEqualTo(Money::of('-2.00', 'GBP')));
        self::assertTrue($transaction->netOfTax()->isEqualTo(Money::of('22.00', 'GBP')));
    }

    #[Test]
    public function aCreditMayBeNothingButTaxRelief(): void
    {
        $transaction = $this->taxed(new CreditNote(), '20.00', [new TaxTotal('VAT_STD', Money::of('20.00', 'GBP'))]);

        self::assertTrue($transaction->netOfTax()->isZero());
    }

    #[Test]
    public function itRefusesTaxBeyondItsAmount(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("A transaction's tax (GBP 20.01) cannot exceed its amount (GBP 20.00).");

        $this->taxed(new CreditNote(), '20.00', [new TaxTotal('VAT_STD', Money::of('20.01', 'GBP'))]);
    }

    #[Test]
    public function itRefusesTaxInAnotherCurrency(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("A transaction's tax must be in the transaction's currency.");

        $this->taxed(new CreditNote(), '20.00', [new TaxTotal('VAT_STD', Money::of('2.00', 'EUR'))]);
    }

    #[Test]
    public function itRefusesACodeNamedTwice(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Tax code VAT_STD appears twice on one transaction; a breakdown is totalled by code.',
        );

        $this->taxed(new CreditNote(), '20.00', [
            new TaxTotal('VAT_STD', Money::of('2.00', 'GBP')),
            new TaxTotal('VAT_RED', Money::of('1.00', 'GBP')),
            new TaxTotal('VAT_STD', Money::of('2.00', 'GBP')),
        ]);
    }

    /**
     * @return iterable<string, array{TransactionType, string}>
     */
    public static function typesThatNeitherRecordNorReverseASupply(): iterable
    {
        yield 'a charge' => [new Charge(), 'charge'];
        yield 'a bad-debt write-off, whose tax stays owed' => [new WriteOff(), 'write_off'];
        yield 'a write-off given back, which posts flat like the write-off' => [
            new WriteOffReversal(),
            'write_off_reversal',
        ];
        yield 'a goodwill credit, whose tax stays owed' => [new GoodwillCredit(), 'goodwill_credit'];
    }

    #[Test]
    #[DataProvider('typesThatNeitherRecordNorReverseASupply')]
    public function aTypeThatNeitherRecordsNorReversesASupplyCannotBeHandedTax(
        TransactionType $type,
        string $wireName,
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            "A {$wireName} transaction cannot carry tax: only a type that records or reverses a supply raises or "
            . 'relieves any.',
        );

        $this->taxed($type, '20.00', [new TaxTotal('VAT_STD', Money::of('2.00', 'GBP'))]);
    }

    #[Test]
    public function anAdditionalChargeCarriesTheTaxItRaisesInsideItsAmount(): void
    {
        $charge = $this->taxed(new AdditionalCharge(), '120.00', [
            new TaxTotal('VAT_STD', Money::of('20.00', 'GBP')),
            new TaxTotal('VAT_ZERO', Money::zero('GBP')),
        ]);

        self::assertSame('20.00', (string) $charge->taxTotal()->getAmount());
        self::assertSame('100.00', (string) $charge->netOfTax()->getAmount());
    }

    #[Test]
    public function aChargeCannotCarryNegativeTax(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'A additional_charge transaction cannot carry negative tax under VAT_RED: a charge raises tax and '
            . 'never relieves any.',
        );

        $this->taxed(new AdditionalCharge(), '20.00', [
            new TaxTotal('VAT_STD', Money::of('4.00', 'GBP')),
            new TaxTotal('VAT_RED', Money::of('-1.00', 'GBP')),
        ]);
    }

    #[Test]
    public function twoFactsAreTheSameWhenTheyShareAnId(): void
    {
        self::assertTrue($this->transaction()->equals($this->transaction()));
    }

    #[Test]
    public function factsWithDifferentIdsDiffer(): void
    {
        $other = new Transaction(
            TransactionId::fromString('txn-2'),
            new Charge(),
            Money::of('42.00', 'GBP'),
            $this->ref(),
            new Provenance(ProvenanceType::Payment, 'pay_1'),
            Instant::of(1_750_000_000),
        );

        self::assertFalse($this->transaction()->equals($other));
    }
}
