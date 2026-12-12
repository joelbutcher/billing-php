<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Financing;

use Brick\Money\Money;
use DomainException;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Financing\LenderAdvancePolicy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Collection\Vector;

#[CoversClass(LenderAdvancePolicy::class)]
final class LenderAdvancePolicyTest extends TestCase
{
    private static function lender(): Provider
    {
        return Provider::fromString('acme_lender');
    }

    private static function ref(string $provider = 'acme_lender'): ExternalRef
    {
        return new ExternalRef(Provider::fromString($provider), 'statement_line', 'line_1');
    }

    private static function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }

    /**
     * @param string ...$orders
     *
     * @return Vector<OrderId>
     */
    private static function orders(string ...$orders): Vector
    {
        $ids = [];

        foreach ($orders as $order) {
            $ids[] = OrderId::fromString($order);
        }

        return new Vector($ids);
    }

    // --- Funding ----------------------------------------------------------------

    #[Test]
    public function anAdvanceFromItsOwnLenderForDistinctOrdersIsFundable(): void
    {
        $this->expectNotToPerformAssertions();

        LenderAdvancePolicy::assertFundable(
            self::lender(),
            self::orders('order-1', 'order-2'),
            self::gbp('0.01'),
            self::ref(),
        );
    }

    #[Test]
    public function aZeroAdvanceIsRefused(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('An advance must be strictly positive.');

        LenderAdvancePolicy::assertFundable(self::lender(), self::orders('order-1'), self::gbp('0.00'), self::ref());
    }

    #[Test]
    public function aNegativeAdvanceIsRefused(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('An advance must be strictly positive.');

        LenderAdvancePolicy::assertFundable(self::lender(), self::orders('order-1'), self::gbp('-1.00'), self::ref());
    }

    #[Test]
    public function anAdvanceForNoOrderIsRefused(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('An advance must pay for at least one order.');

        LenderAdvancePolicy::assertFundable(self::lender(), self::orders(), self::gbp('900.00'), self::ref());
    }

    #[Test]
    public function anAdvanceNamingAnOrderTwiceIsRefused(): void
    {
        // Sharing it out would offer the same obligation twice, which no funding plan accepts.
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('An advance cannot name order order-1 twice.');

        LenderAdvancePolicy::assertFundable(
            self::lender(),
            self::orders('order-1', 'order-2', 'order-1'),
            self::gbp('900.00'),
            self::ref(),
        );
    }

    #[Test]
    public function anAdvanceWhoseReferenceNamesAnotherLenderIsRefused(): void
    {
        // The reference's provider picks the lender_clearing account the advance posts to.
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('The advance reference names other_lender, but the advance is from acme_lender.');

        LenderAdvancePolicy::assertFundable(
            self::lender(),
            self::orders('order-1'),
            self::gbp('900.00'),
            self::ref('other_lender'),
        );
    }

    // --- Commission -------------------------------------------------------------

    #[Test]
    public function aCommissionInTheAdvanceCurrencyFromTheLenderIsAccepted(): void
    {
        $this->expectNotToPerformAssertions();

        LenderAdvancePolicy::assertCommission(self::lender(), self::gbp('900.00'), self::gbp('0.01'), self::ref());
    }

    /**
     * @return iterable<string, array{Money, ExternalRef, non-empty-string}>
     */
    public static function malformedCommissions(): iterable
    {
        yield 'zero' => [self::gbp('0.00'), self::ref(), 'A commission must be strictly positive.'];
        yield 'negative' => [self::gbp('-5.00'), self::ref(), 'A commission must be strictly positive.'];
        yield 'another currency' => [
            Money::of('5.00', 'EUR'),
            self::ref(),
            'A commission must share the advance currency.',
        ];
        yield 'another lender' => [
            self::gbp('5.00'),
            self::ref('other_lender'),
            'The commission reference names other_lender, but the advance is from acme_lender.',
        ];
    }

    /**
     * @param non-empty-string $message
     */
    #[Test]
    #[DataProvider('malformedCommissions')]
    public function aMalformedCommissionIsRefused(Money $amount, ExternalRef $ref, string $message): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($message);

        LenderAdvancePolicy::assertCommission(self::lender(), self::gbp('900.00'), $amount, $ref);
    }

    // --- Commission clawback ----------------------------------------------------

    #[Test]
    public function commissionCanBeTakenBackUpToExactlyWhatWasRecorded(): void
    {
        $this->expectNotToPerformAssertions();

        LenderAdvancePolicy::assertCommissionClawback(
            self::lender(),
            self::gbp('900.00'),
            self::gbp('100.00'),
            self::gbp('60.00'),
            self::gbp('40.00'),
            self::ref(),
        );
    }

    #[Test]
    public function takingBackMoreCommissionThanWasRecordedIsRefused(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'Commission taken back cannot exceed the GBP 100.00 of commission recorded on the advance.',
        );

        LenderAdvancePolicy::assertCommissionClawback(
            self::lender(),
            self::gbp('900.00'),
            self::gbp('100.00'),
            self::gbp('60.00'),
            self::gbp('40.01'),
            self::ref(),
        );
    }

    /**
     * @return iterable<string, array{Money, ExternalRef, non-empty-string}>
     */
    public static function malformedCommissionClawbacks(): iterable
    {
        yield 'zero' => [self::gbp('0.00'), self::ref(), 'A commission clawback must be strictly positive.'];
        yield 'another currency' => [
            Money::of('5.00', 'EUR'),
            self::ref(),
            'A commission clawback must share the advance currency.',
        ];
        yield 'another lender' => [
            self::gbp('5.00'),
            self::ref('other_lender'),
            'The commission clawback reference names other_lender, but the advance is from acme_lender.',
        ];
    }

    /**
     * @param non-empty-string $message
     */
    #[Test]
    #[DataProvider('malformedCommissionClawbacks')]
    public function aMalformedCommissionClawbackIsRefused(Money $amount, ExternalRef $ref, string $message): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($message);

        LenderAdvancePolicy::assertCommissionClawback(
            self::lender(),
            self::gbp('900.00'),
            self::gbp('100.00'),
            self::gbp('0.00'),
            $amount,
            $ref,
        );
    }

    // --- Returns ----------------------------------------------------------------

    #[Test]
    public function returnsCanGiveBackExactlyTheWholeAdvance(): void
    {
        $this->expectNotToPerformAssertions();

        LenderAdvancePolicy::assertReturn(
            self::lender(),
            self::gbp('900.00'),
            self::gbp('500.00'),
            self::gbp('400.00'),
            self::ref(),
            'refund to the lender',
        );
    }

    #[Test]
    public function returnsBeyondTheAdvanceAreRefusedRatherThanCapped(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'A clawback of GBP 400.01 would give back more than the GBP 900.00 advanced; GBP 500.00 has gone back already.',
        );

        LenderAdvancePolicy::assertReturn(
            self::lender(),
            self::gbp('900.00'),
            self::gbp('500.00'),
            self::gbp('400.01'),
            self::ref(),
            'clawback',
        );
    }

    /**
     * @return iterable<string, array{Money, ExternalRef, non-empty-string}>
     */
    public static function malformedReturns(): iterable
    {
        yield 'zero' => [self::gbp('0.00'), self::ref(), 'A refund to the lender must be strictly positive.'];
        yield 'another currency' => [
            Money::of('5.00', 'EUR'),
            self::ref(),
            'A refund to the lender must share the advance currency.',
        ];
        yield 'another lender' => [
            self::gbp('5.00'),
            self::ref('other_lender'),
            'The refund to the lender reference names other_lender, but the advance is from acme_lender.',
        ];
    }

    /**
     * @param non-empty-string $message
     */
    #[Test]
    #[DataProvider('malformedReturns')]
    public function aMalformedReturnIsRefused(Money $amount, ExternalRef $ref, string $message): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($message);

        LenderAdvancePolicy::assertReturn(
            self::lender(),
            self::gbp('900.00'),
            self::gbp('0.00'),
            $amount,
            $ref,
            'refund to the lender',
        );
    }

    // --- An early ending ----------------------------------------------------------

    #[Test]
    public function partsThatAddUpToTheLendersFigureAreAccepted(): void
    {
        $this->expectNotToPerformAssertions();

        LenderAdvancePolicy::assertEarlyEnding(self::gbp('500.00'), self::gbp('300.00'), self::gbp('200.00'));
        LenderAdvancePolicy::assertEarlyEnding(self::gbp('500.00'), self::gbp('500.00'), self::gbp('0.00'));
        LenderAdvancePolicy::assertEarlyEnding(self::gbp('500.00'), self::gbp('0.00'), self::gbp('500.00'));
    }

    #[Test]
    public function partsThatDoNotAddUpAreRefused(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('the parts add up to GBP 450.00, not the lender\'s GBP 500.00');

        LenderAdvancePolicy::assertEarlyEnding(self::gbp('500.00'), self::gbp('300.00'), self::gbp('150.00'));
    }

    /**
     * @return iterable<string, array{Money, Money, Money, non-empty-string}>
     */
    public static function malformedEarlyEndings(): iterable
    {
        yield 'nothing taken' => [
            self::gbp('0.00'),
            self::gbp('0.00'),
            self::gbp('0.00'),
            'An early ending must take back a strictly positive amount.',
        ];
        yield 'less than nothing taken' => [
            self::gbp('-10.00'),
            self::gbp('-10.00'),
            self::gbp('0.00'),
            'An early ending must take back a strictly positive amount.',
        ];
        yield 'an undone part in another currency' => [
            self::gbp('500.00'),
            Money::of('300.00', 'EUR'),
            self::gbp('200.00'),
            'Both parts of an early ending must be in the lender\'s currency.',
        ];
        yield 'an owed-again part in another currency' => [
            self::gbp('500.00'),
            self::gbp('300.00'),
            Money::of('200.00', 'EUR'),
            'Both parts of an early ending must be in the lender\'s currency.',
        ];
        yield 'a negative undone part' => [
            self::gbp('500.00'),
            self::gbp('-50.00'),
            self::gbp('550.00'),
            'Neither part of an early ending can be negative.',
        ];
        yield 'a negative owed-again part' => [
            self::gbp('500.00'),
            self::gbp('550.00'),
            self::gbp('-50.00'),
            'Neither part of an early ending can be negative.',
        ];
    }

    /**
     * @param non-empty-string $message
     */
    #[Test]
    #[DataProvider('malformedEarlyEndings')]
    public function aMalformedEarlyEndingIsRefused(Money $taken, Money $undone, Money $owedAgain, string $message): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($message);

        LenderAdvancePolicy::assertEarlyEnding($taken, $undone, $owedAgain);
    }

    #[Test]
    public function taxCanBeStatedOnAnUndonePartOrNoneAtAll(): void
    {
        $this->expectNotToPerformAssertions();

        LenderAdvancePolicy::assertTaxOnlyOnWhatIsUndone(self::gbp('300.00'), [new TaxTotal(
            'VAT',
            self::gbp('50.00'),
        )]);
        LenderAdvancePolicy::assertTaxOnlyOnWhatIsUndone(self::gbp('0.00'), []);
    }

    #[Test]
    public function taxOnAnEndingThatUndoesNothingIsRefused(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('An early ending that undoes none of the sale has no tax to relieve.');

        LenderAdvancePolicy::assertTaxOnlyOnWhatIsUndone(self::gbp('0.00'), [new TaxTotal('VAT', self::gbp('50.00'))]);
    }

    #[Test]
    public function anEarlyEndingNeedsTwoDifferentTransactionIds(): void
    {
        LenderAdvancePolicy::assertDistinctTransactions(
            TransactionId::fromString('txn-end-rtl'),
            TransactionId::fromString('txn-end-clw'),
        );

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'An early ending needs two different transaction ids; txn-end was given for both.',
        );

        LenderAdvancePolicy::assertDistinctTransactions(
            TransactionId::fromString('txn-end'),
            TransactionId::fromString('txn-end'),
        );
    }

    /**
     * @return array<string, array{kind: non-empty-string, amount: Money, undone?: Money}>
     */
    private static function recordedEnding(): array
    {
        return ['END-1' => [
            'kind' => 'early_ending',
            'amount' => self::gbp('500.00'),
            'undone' => self::gbp('300.00'),
        ]];
    }

    private static function end(): ExternalRef
    {
        return new ExternalRef(self::lender(), 'early_ending', 'END-1');
    }

    #[Test]
    public function theSameEndingAgainIsARepeat(): void
    {
        self::assertTrue(LenderAdvancePolicy::isRepeatedEnding(
            self::recordedEnding(),
            self::end(),
            self::gbp('500.00'),
            self::gbp('300.00'),
        ));
        self::assertFalse(LenderAdvancePolicy::isRepeatedEnding(
            [],
            self::end(),
            self::gbp('500.00'),
            self::gbp('300.00'),
        ));
    }

    #[Test]
    public function anEndingReferenceReusedForAnotherSplitIsRefused(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('END-1 was already recorded as GBP 500.00 with GBP 300.00 undone.');

        LenderAdvancePolicy::isRepeatedEnding(
            self::recordedEnding(),
            self::end(),
            self::gbp('500.00'),
            self::gbp('100.00'),
        );
    }

    #[Test]
    public function anEndingReferenceReusedForAnotherFigureIsRefusedAsAnotherFigure(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('END-1 was already recorded as GBP 500.00.');

        LenderAdvancePolicy::isRepeatedEnding(
            self::recordedEnding(),
            self::end(),
            self::gbp('450.00'),
            self::gbp('300.00'),
        );
    }

    #[Test]
    public function anEndingWhoseUndonePartIsInAnotherCurrencyIsRefusedWhetherNewOrRepeated(): void
    {
        foreach ([[], self::recordedEnding()] as $recorded) {
            try {
                LenderAdvancePolicy::isRepeatedEnding(
                    $recorded,
                    self::end(),
                    self::gbp('500.00'),
                    Money::of('300.00', 'EUR'),
                );
                self::fail('An undone part in another currency was accepted.');
            } catch (DomainException $refusal) {
                self::assertSame(
                    "Both parts of an early ending must be in the lender's currency.",
                    $refusal->getMessage(),
                );
            }
        }
    }

    // --- A fact recorded twice --------------------------------------------------

    /**
     * @return array<string, array{kind: non-empty-string, amount: Money}>
     */
    private static function recordedClawback(): array
    {
        return ['CLW-1' => ['kind' => 'clawback', 'amount' => self::gbp('400.00')]];
    }

    private static function clw(): ExternalRef
    {
        return new ExternalRef(self::lender(), 'advance_clawback', 'CLW-1');
    }

    #[Test]
    public function anUnusedReferenceIsNotARepeat(): void
    {
        self::assertFalse(LenderAdvancePolicy::isRepeat([], self::clw(), 'clawback', self::gbp('400.00')));
        self::assertFalse(LenderAdvancePolicy::isRepeat(
            [],
            new ExternalRef(self::lender(), 'advance_clawback', 'CLW-2'),
            'clawback',
            self::gbp('400.00'),
        ));
    }

    #[Test]
    public function theSameFactAgainIsARepeat(): void
    {
        self::assertTrue(LenderAdvancePolicy::isRepeat(
            self::recordedClawback(),
            self::clw(),
            'clawback',
            self::gbp('400.00'),
        ));
    }

    #[Test]
    public function aReferenceReusedForAnotherAmountIsRefused(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('CLW-1 was already recorded as GBP 400.00');

        LenderAdvancePolicy::isRepeat(self::recordedClawback(), self::clw(), 'clawback', self::gbp('450.00'));
    }

    #[Test]
    public function aReferenceReusedInAnotherCurrencyIsRefusedAsAnotherAmount(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('CLW-1 was already recorded as GBP 400.00');

        LenderAdvancePolicy::isRepeat(self::recordedClawback(), self::clw(), 'clawback', Money::of('400.00', 'EUR'));
    }

    #[Test]
    public function aReferenceReusedForAnotherKindIsRefused(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('CLW-1 was already recorded as a clawback');

        LenderAdvancePolicy::isRepeat(self::recordedClawback(), self::clw(), 'refund_to_lender', self::gbp('400.00'));
    }

    #[Test]
    public function aReferenceReusedForAnotherKindAndAmountIsRefusedAsAnotherKind(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('CLW-1 was already recorded as a clawback');

        LenderAdvancePolicy::isRepeat(self::recordedClawback(), self::clw(), 'commission', self::gbp('1.00'));
    }

    /**
     * @return iterable<string, array{non-empty-string, non-empty-string}>
     */
    public static function namedKinds(): iterable
    {
        yield 'a vowel takes an' => ['advance', 'CLW-1 was already recorded as an advance.'];
        yield 'only the first letter decides' => [
            'early_ending',
            'CLW-1 was already recorded as an early ending.',
        ];
        yield 'a consonant takes a' => ['clawback', 'CLW-1 was already recorded as a clawback.'];
        yield 'an underscore reads as a space' => [
            'commission_clawback',
            'CLW-1 was already recorded as a commission clawback.',
        ];
    }

    /**
     * @param non-empty-string $kind
     * @param non-empty-string $message
     */
    #[Test]
    #[DataProvider('namedKinds')]
    public function theRefusalNamesTheEarlierKindInPlainWords(string $kind, string $message): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage($message);

        LenderAdvancePolicy::isRepeat(
            ['CLW-1' => ['kind' => $kind, 'amount' => self::gbp('400.00')]],
            self::clw(),
            'refund_to_lender',
            self::gbp('400.00'),
        );
    }

    #[Test]
    public function aReferenceNamingTheLenderPassesTheLenderCheck(): void
    {
        LenderAdvancePolicy::assertNamesTheLender(self::lender(), self::ref(), 'clawback');

        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function aReferenceNamingAnotherLenderFailsTheLenderCheck(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'The clawback reference names other_lender, but the advance is from acme_lender.',
        );

        LenderAdvancePolicy::assertNamesTheLender(self::lender(), self::ref('other_lender'), 'clawback');
    }
}
