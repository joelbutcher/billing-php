<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ordering;

use Brick\DateTime\Instant;
use Brick\Money\Currency;
use Brick\Money\Money;
use DomainException;
use JoelButcher\Billing\Contracts\Ordering\CreditableLine;
use JoelButcher\Billing\Contracts\Ordering\CreditableTax;
use JoelButcher\Billing\Contracts\Ordering\CreditedLine;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Ordering\OrderState;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Ordering\TaxTreatment;
use JoelButcher\Billing\Core\Ordering\CreditNotePolicy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(CreditNotePolicy::class)]
final class CreditNotePolicyTest extends TestCase
{
    #[Test]
    public function itBuildsASignedLineThatReconciles(): void
    {
        $line = self::credit('25.00', [self::tax('VAT_STD', '5.00')]);

        self::assertTrue($line->isSigned());
        self::assertTrue(Money::of('-25.00', 'GBP')->isEqualTo($line->unitAmount));
        self::assertTrue(Money::of('-5.00', 'GBP')->isEqualTo($line->taxTotal()));
        // The OrderLine constructor reconciles this itself; asserting it here
        // pins that a credit line is built to satisfy the same identity.
        self::assertTrue(Money::of('-30.00', 'GBP')->isEqualTo($line->lineTotal));
        self::assertTrue(Money::of('-25.00', 'GBP')->isEqualTo($line->netOfTax()));
    }

    #[Test]
    public function itCreditsTheTaxYouSupplyRatherThanDerivingIt(): void
    {
        // The original rate would give 8.00 on 40.00; the consumer's own figure stands.
        $line = self::credit('40.00', [self::tax('VAT_STD', '8.10')]);

        self::assertTrue(Money::of('-8.10', 'GBP')->isEqualTo($line->taxTotal()));
        self::assertSame(TaxTreatment::Exclusive, $line->taxLines[0]->treatment);
        self::assertSame('VAT_STD', $line->taxLines[0]->code);
        self::assertSame('VAT_STD', $line->taxLines[0]->label);
    }

    #[Test]
    public function aPartialCreditMayLeaveACodeOutOrCreditNoneOfIt(): void
    {
        self::assertSame([], self::credit('40.00', [])->taxLines);
        self::assertTrue(
            Money::zero('GBP')->isEqualTo(self::credit('40.00', [self::tax('VAT_STD', '0.00')])->taxTotal()),
        );
    }

    #[Test]
    public function aPartialCreditMayTakeEverythingABucketHasLeft(): void
    {
        $line = self::credit('10.00', [self::tax('VAT_STD', '5.00')], self::position(creditedTax: '15.00'));

        self::assertTrue(Money::of('-5.00', 'GBP')->isEqualTo($line->taxTotal()));
    }

    #[Test]
    public function aCreditThatClearsTheLineWithAllItsTaxIsAccepted(): void
    {
        $line = self::credit('70.00', [self::tax('VAT_STD', '14.00')], self::position('30.00', '6.00'));

        self::assertTrue(Money::of('-84.00', 'GBP')->isEqualTo($line->lineTotal));
    }

    #[Test]
    public function itRefusesACodeTheLineNeverBore(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'Cannot credit tax under VAT_RED against line line-1: the line bore no tax under it.',
        );

        self::credit('10.00', [self::tax('VAT_RED', '0.50')]);
    }

    #[Test]
    public function itRefusesACodeNamedTwice(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            "Tax code VAT_STD is credited twice on one credit line; a credit's tax is totalled by code.",
        );

        self::credit('10.00', [self::tax('VAT_STD', '1.00'), self::tax('VAT_STD', '1.00')]);
    }

    #[Test]
    public function itRefusesNegativeTax(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'Cannot credit -0.01 GBP of tax under VAT_STD: credited tax must be zero or positive.',
        );

        self::credit('10.00', [self::tax('VAT_STD', '-0.01')]);
    }

    #[Test]
    public function itRefusesTaxInAnotherCurrency(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('The credited tax currency must match the order currency GBP.');

        self::credit('10.00', [new TaxTotal('VAT_STD', Money::of('2.00', 'EUR'))]);
    }

    #[Test]
    public function itRefusesMoreTaxThanTheBucketHasLeft(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'Cannot credit 5.01 GBP of tax under VAT_STD against line line-1: that is more than the 5.00 GBP '
            . 'still creditable under it.',
        );

        self::credit('10.00', [self::tax('VAT_STD', '5.01')], self::position(creditedTax: '15.00'));
    }

    #[Test]
    public function aCreditThatClearsTheLineMustClearItsTax(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'Crediting the rest of line line-1 would leave 0.01 GBP of tax under VAT_STD uncredited; a credit that '
            . 'clears the line must clear each of its tax buckets.',
        );

        self::credit('100.00', [self::tax('VAT_STD', '19.99')]);
    }

    #[Test]
    public function aCreditThatClearsTheLineCannotLeaveACodeOut(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('would leave 20.00 GBP of tax under VAT_STD uncredited');

        self::credit('100.00', []);
    }

    #[Test]
    public function itRefusesToCreditMoreThanWasCharged(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'Cannot credit 70.01 GBP against line line-1: that is more than the 70.00 GBP still creditable on it.',
        );

        self::credit('70.01', [], self::position('30.00'));
    }

    #[Test]
    public function itRefusesANegativeCreditBecauseThatIsACharge(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'Cannot credit -10.00 GBP: a credit must be strictly positive, and a negative one is a charge that '
            . 'belongs on its own document.',
        );

        self::credit('-10.00', []);
    }

    #[Test]
    public function itRefusesACreditOfNothing(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Cannot credit 0.00 GBP: a credit must be strictly positive');

        self::credit('0.00', []);
    }

    #[Test]
    public function onlyACorrectiveDocumentMayCarryACreditLine(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('only a corrective document');

        self::credit('10.00', [], origin: OrderOrigin::Checkout);
    }

    #[Test]
    public function aPlacedDocumentIsFrozen(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('lines are frozen once placed');

        self::credit('10.00', [], state: OrderState::Placed);
    }

    #[Test]
    public function aCreditInAnotherCurrencyIsRefused(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('The credit currency must match the order currency EUR.');

        self::credit('10.00', [], currency: Currency::of('EUR'));
    }

    #[Test]
    public function reconcilingWithNoStreamHistoryLeavesTheCallerSuppliedPositionUnchanged(): void
    {
        $position = self::position(credited: '30.00');

        $reconciled = CreditNotePolicy::reconcileCreditedPosition($position, Money::of('0.00', 'GBP'), []);

        self::assertTrue($position->creditedNet->isEqualTo($reconciled->creditedNet));
        self::assertTrue($position->taxes[0]->credited->isEqualTo($reconciled->taxes[0]->credited));
    }

    #[Test]
    public function reconcilingAddsStreamHistoryOnTopOfTheCallerSuppliedBaseline(): void
    {
        $reconciled = CreditNotePolicy::reconcileCreditedPosition(
            self::position(credited: '30.00'),
            Money::of('40.00', 'GBP'),
            ['VAT_STD' => Money::of('8.00', 'GBP')],
        );

        self::assertTrue(Money::of('70.00', 'GBP')->isEqualTo($reconciled->creditedNet));
        self::assertTrue(Money::of('8.00', 'GBP')->isEqualTo($reconciled->taxes[0]->credited));
    }

    #[Test]
    public function reconcilingLeavesAnUntrackedTaxBucketAtItsCallerSuppliedFigure(): void
    {
        // A bucket the aggregate has never credited against has no entry in
        // $creditedTaxByCode at all — the fallback to zero must not be skipped.
        $reconciled = CreditNotePolicy::reconcileCreditedPosition(
            self::position(credited: '30.00'),
            Money::of('40.00', 'GBP'),
            [],
        );

        self::assertTrue(Money::of('0.00', 'GBP')->isEqualTo($reconciled->taxes[0]->credited));
    }

    /**
     * @param non-empty-string $net
     * @param list<TaxTotal> $taxes
     */
    private static function credit(
        string $net,
        array $taxes,
        ?CreditableLine $position = null,
        OrderOrigin $origin = OrderOrigin::CreditNote,
        OrderState $state = OrderState::Drafted,
        ?Currency $currency = null,
    ): OrderLine {
        return CreditNotePolicy::creditLine(
            $state,
            $origin,
            $currency ?? Currency::of('GBP'),
            LineId::fromString('credit-1'),
            $position ?? self::position(),
            Money::of($net, 'GBP'),
            $taxes,
            'Returned: annual plan',
        );
    }

    /**
     * @param non-empty-string $code
     * @param non-empty-string $amount
     */
    private static function tax(string $code, string $amount): TaxTotal
    {
        return new TaxTotal($code, Money::of($amount, 'GBP'));
    }

    private static function position(string $credited = '0.00', string $creditedTax = '0.00'): CreditableLine
    {
        return new CreditableLine(
            new CreditedLine(OrderId::fromString('order-1'), LineId::fromString('line-1'), Instant::of(1_700_000_000)),
            Money::of('100.00', 'GBP'),
            Money::of($credited, 'GBP'),
            [new CreditableTax('VAT_STD', Money::of('20.00', 'GBP'), Money::of($creditedTax, 'GBP'))],
        );
    }
}
