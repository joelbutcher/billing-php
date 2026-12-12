<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ordering;

use Brick\Money\Currency;
use Brick\Money\Money;
use DomainException;
use JoelButcher\Billing\Contracts\Ordering\DiscountKind;
use JoelButcher\Billing\Contracts\Ordering\DiscountSnapshot;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Ordering\OrderState;
use JoelButcher\Billing\Contracts\Ordering\TaxLine;
use JoelButcher\Billing\Contracts\Ordering\TaxTreatment;
use JoelButcher\Billing\Core\Ordering\OrderPolicy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

#[CoversClass(OrderPolicy::class)]
final class OrderPolicyTest extends TestCase
{
    // --- assertLineCanBeAdded ---

    #[Test]
    public function aLineCanBeAddedToADraftedOrderWhenItIsNewAllowedAndInCurrency(): void
    {
        OrderPolicy::assertLineCanBeAdded(
            OrderState::Drafted,
            OrderOrigin::Checkout,
            $this->gbp(),
            $this->lines($this->line('10.00', id: 'existing')),
            $this->line('5.00', id: 'new'),
        );
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function aLineCannotBeAddedOnceTheOrderLeavesDrafted(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'Cannot add a line to an order in the placed state; lines are frozen once placed.',
        );

        OrderPolicy::assertLineCanBeAdded(
            OrderState::Placed,
            OrderOrigin::Checkout,
            $this->gbp(),
            [],
            $this->line('5.00'),
        );
    }

    #[Test]
    public function aLineThatAlreadyExistsCannotBeAdded(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Order line dupe already exists; use adjustLine to change it.');

        OrderPolicy::assertLineCanBeAdded(
            OrderState::Drafted,
            OrderOrigin::Checkout,
            $this->gbp(),
            $this->lines($this->line('10.00', id: 'dupe')),
            $this->line('5.00', id: 'dupe'),
        );
    }

    #[Test]
    public function aLineInAnotherCurrencyCannotBeAdded(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('The order line currency must match the order currency GBP.');

        OrderPolicy::assertLineCanBeAdded(
            OrderState::Drafted,
            OrderOrigin::Checkout,
            $this->gbp(),
            [],
            $this->line('5.00', 'EUR'),
        );
    }

    #[Test]
    public function aSignedLineCannotBeAddedToANonRecurringOrder(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'Signed (negative) order lines are only permitted on corrective documents — a recurring invoice, an adjustment or a credit note.',
        );

        OrderPolicy::assertLineCanBeAdded(
            OrderState::Drafted,
            OrderOrigin::Checkout,
            $this->gbp(),
            [],
            $this->line('-5.00'),
        );
    }

    // --- assertLineCanBeRemoved ---

    #[Test]
    public function aLineThatExistsCanBeRemovedFromADraftedOrder(): void
    {
        OrderPolicy::assertLineCanBeRemoved(
            OrderState::Drafted,
            $this->lines($this->line('10.00', id: 'gone')),
            LineId::fromString('gone'),
        );
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function aLineCannotBeRemovedOnceTheOrderLeavesDrafted(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'Cannot remove a line from an order in the placed state; lines are frozen once placed.',
        );

        OrderPolicy::assertLineCanBeRemoved(OrderState::Placed, [], LineId::fromString('x'));
    }

    #[Test]
    public function aLineThatDoesNotExistCannotBeRemoved(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Order line ghost does not exist and cannot be removed.');

        OrderPolicy::assertLineCanBeRemoved(OrderState::Drafted, [], LineId::fromString('ghost'));
    }

    // --- assertLineCanBeAdjusted ---

    #[Test]
    public function anExistingLineCanBeAdjustedOnADraftedOrder(): void
    {
        OrderPolicy::assertLineCanBeAdjusted(
            OrderState::Drafted,
            OrderOrigin::Checkout,
            $this->gbp(),
            $this->lines($this->line('10.00', id: 'edit')),
            $this->line('12.00', id: 'edit'),
        );
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function aLineThatDoesNotExistCannotBeAdjusted(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Order line ghost does not exist and cannot be adjusted.');

        OrderPolicy::assertLineCanBeAdjusted(
            OrderState::Drafted,
            OrderOrigin::Checkout,
            $this->gbp(),
            [],
            $this->line('12.00', id: 'ghost'),
        );
    }

    #[Test]
    public function aLineCannotBeAdjustedOnceTheOrderLeavesDrafted(): void
    {
        // The line exists and is valid, so only the frozen-once-placed guard can refuse it:
        // adjusting a placed order's line would change what was priced after it was frozen.
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'Cannot adjust a line on an order in the placed state; lines are frozen once placed.',
        );

        OrderPolicy::assertLineCanBeAdjusted(
            OrderState::Placed,
            OrderOrigin::Checkout,
            $this->gbp(),
            $this->lines($this->line('10.00', id: 'edit')),
            $this->line('12.00', id: 'edit'),
        );
    }

    #[Test]
    public function aLineCannotBeAdjustedIntoAnotherCurrency(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('The order line currency must match the order currency GBP.');

        OrderPolicy::assertLineCanBeAdjusted(
            OrderState::Drafted,
            OrderOrigin::Checkout,
            $this->gbp(),
            $this->lines($this->line('10.00', id: 'edit')),
            $this->line('12.00', 'EUR', id: 'edit'),
        );
    }

    #[Test]
    public function aLineCannotBeAdjustedToANegativeAmountOnANonCorrectiveOrder(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'Signed (negative) order lines are only permitted on corrective documents — a recurring invoice, an adjustment or a credit note.',
        );

        OrderPolicy::assertLineCanBeAdjusted(
            OrderState::Drafted,
            OrderOrigin::Checkout,
            $this->gbp(),
            $this->lines($this->line('10.00', id: 'edit')),
            $this->line('-12.00', id: 'edit'),
        );
    }

    // --- assertDiscountCanBeApplied ---

    #[Test]
    public function aDiscountInCurrencyCanBeAppliedToADraftedOrder(): void
    {
        OrderPolicy::assertDiscountCanBeApplied(OrderState::Drafted, $this->gbp(), $this->discount('5.00'));
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function aDiscountCannotBeAppliedOnceTheOrderLeavesDrafted(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'Cannot apply a discount to an order in the placed state; lines are frozen once placed.',
        );

        OrderPolicy::assertDiscountCanBeApplied(OrderState::Placed, $this->gbp(), $this->discount('5.00'));
    }

    #[Test]
    public function aDiscountInAnotherCurrencyCannotBeApplied(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('The discount currency must match the order currency GBP.');

        OrderPolicy::assertDiscountCanBeApplied(OrderState::Drafted, $this->gbp(), $this->discount('5.00', 'EUR'));
    }

    // --- priceForPlacement ---

    #[Test]
    public function priceForPlacementFreezesTheAmountDueForAValidDraft(): void
    {
        $pricing = OrderPolicy::priceForPlacement(
            OrderState::Drafted,
            OrderOrigin::Checkout,
            $this->lines($this->line('40.00', id: 'a'), $this->line('60.00', id: 'b')),
            [],
        );

        self::assertTrue(Money::of('100.00', 'GBP')->isEqualTo($pricing->totals->amountDue));
        self::assertSame([], $pricing->totals->taxes);
        self::assertFalse($pricing->netsToCredit(), 'A positive net owes the customer nothing back.');
    }

    #[Test]
    public function priceForPlacementFreezesTheTaxBreakdownAlongsideTheAmountDue(): void
    {
        $pricing = OrderPolicy::priceForPlacement(
            OrderState::Drafted,
            OrderOrigin::Checkout,
            $this->lines($this->taxedLine('120.00', '100.00', 'VAT_STD', '20.00')),
            [],
        );

        self::assertTrue(Money::of('120.00', 'GBP')->isEqualTo($pricing->totals->amountDue));
        self::assertTrue(Money::of('100.00', 'GBP')->isEqualTo($pricing->totals->netOfTax()));
        self::assertSame('VAT_STD', $pricing->totals->taxes[0]->code);
    }

    #[Test]
    public function priceForPlacementRejectsADiscountThatEatsPastTheNetIntoTheTax(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'A discount cannot exceed the charges it discounts; it is never customer credit.',
        );

        OrderPolicy::priceForPlacement(
            OrderState::Drafted,
            OrderOrigin::Checkout,
            $this->lines($this->taxedLine('120.00', '100.00', 'VAT_STD', '20.00')),
            [$this->discount('110.00')],
        );
    }

    #[Test]
    public function aDiscountWithinTheChargesNeverRaisesMoreCreditThanTheCreditLinesReturn(): void
    {
        // 100.00 charged, 50.00 credited and 80.00 off: the document nets to 30.00 of credit,
        // which is within the 50.00 the credit line returns.
        $pricing = OrderPolicy::priceForPlacement(
            OrderState::Drafted,
            OrderOrigin::RecurringInvoice,
            $this->lines($this->line('100.00', id: 'charge'), $this->line('-50.00', id: 'credit')),
            [$this->discount('80.00')],
        );

        self::assertTrue($pricing->totals->amountDue->isZero());
        self::assertSame('30.00', (string) $pricing->creditExcess->amountDue->getAmount());
    }

    #[Test]
    public function priceForPlacementRejectsCreditAndADiscountThatTogetherLeaveTheNetBelowTheTax(): void
    {
        // The discount fits within the charge, but the credit line takes the net below the
        // charge's 20.00 of tax while the document still totals 10.00 due.
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'An order discount cannot reduce the amount due below its tax; restate the tax lines instead.',
        );

        OrderPolicy::priceForPlacement(
            OrderState::Drafted,
            OrderOrigin::RecurringInvoice,
            $this->lines($this->taxedLine('120.00', '100.00', 'VAT_STD', '20.00'), $this->line('-10.00', id: 'credit')),
            [$this->discount('100.00')],
        );
    }

    #[Test]
    public function priceForPlacementRejectsAnIllegalStateBeforeAnythingElse(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Cannot place an order in the placed state.');

        // Lines empty too, but the transition guard must fire first.
        OrderPolicy::priceForPlacement(OrderState::Placed, OrderOrigin::Checkout, [], []);
    }

    #[Test]
    public function priceForPlacementRejectsAnEmptyOrder(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('An order must have at least one line before it can be placed.');

        OrderPolicy::priceForPlacement(OrderState::Drafted, OrderOrigin::Checkout, [], []);
    }

    #[Test]
    public function priceForPlacementRejectsANegativeAmountDue(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('An order cannot be placed with a negative amount due.');

        OrderPolicy::priceForPlacement(
            OrderState::Drafted,
            OrderOrigin::Checkout,
            $this->lines($this->line('-20.00', id: 'a'), $this->line('5.00', id: 'b')),
            [],
        );
    }

    #[Test]
    public function aCorrectiveDocumentThatNetsBelowZeroPlacesAtZeroAndCreditsTheExcess(): void
    {
        // A mid-cycle downgrade whose proration credit exceeds the new cycle
        // charge is ordinary SaaS billing, not an error. The obligation is
        // never negative, so it freezes at zero and the excess is owed back.
        $pricing = OrderPolicy::priceForPlacement(
            OrderState::Drafted,
            OrderOrigin::CreditNote,
            $this->lines($this->line('-50.00', id: 'a'), $this->line('20.00', id: 'b')),
            [],
        );

        self::assertTrue($pricing->totals->amountDue->isZero(), 'An obligation is never negative.');
        self::assertSame([], $pricing->totals->taxes, 'A document that netted wholly to credit supplies nothing.');
        self::assertTrue($pricing->netsToCredit());
        self::assertTrue(Money::of('30.00', 'GBP')->isEqualTo($pricing->creditExcess->amountDue));
    }

    #[Test]
    public function aTaxedCorrectiveDocumentThatNetsBelowZeroCarriesItsTaxOnTheCredit(): void
    {
        // Pricing computed the per-code tax; netting must hand it on, not drop it.
        $pricing = OrderPolicy::priceForPlacement(
            OrderState::Drafted,
            OrderOrigin::CreditNote,
            $this->lines($this->taxedLine('-120.00', '-100.00', 'VAT_STD', '-20.00')),
            [],
        );

        self::assertSame([], $pricing->totals->taxes);
        self::assertTrue(Money::of('120.00', 'GBP')->isEqualTo($pricing->creditExcess->amountDue));
        self::assertSame('VAT_STD', $pricing->creditExcess->taxes[0]->code);
        self::assertTrue(Money::of('20.00', 'GBP')->isEqualTo($pricing->creditExcess->taxes[0]->amount));
    }

    #[Test]
    public function aCorrectiveDocumentThatStillNetsPositiveIsPricedNormally(): void
    {
        $pricing = OrderPolicy::priceForPlacement(
            OrderState::Drafted,
            OrderOrigin::CreditNote,
            $this->lines($this->line('-20.00', id: 'a'), $this->line('50.00', id: 'b')),
            [],
        );

        self::assertTrue(Money::of('30.00', 'GBP')->isEqualTo($pricing->totals->amountDue));
        self::assertFalse($pricing->netsToCredit(), 'Netting above zero owes nothing back.');
    }

    // --- assertPaymentDeadlineCanBeSet ---

    #[Test]
    #[DataProvider('liveStates')]
    public function aPaymentDeadlineCanBeSetOnALiveOrder(OrderState $state): void
    {
        OrderPolicy::assertPaymentDeadlineCanBeSet($state);
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    #[DataProvider('nonLiveStates')]
    public function aPaymentDeadlineCannotBeSetOnANonLiveOrder(OrderState $state): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A payment deadline can only be set on a placed or partially paid order.');

        OrderPolicy::assertPaymentDeadlineCanBeSet($state);
    }

    // --- assertSettlementCanBeSuspended / Resumed ---

    #[Test]
    #[DataProvider('liveStates')]
    public function settlementCanBeSuspendedOnALiveOrderThatIsNotYetSuspended(OrderState $state): void
    {
        OrderPolicy::assertSettlementCanBeSuspended($state, false);
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    #[DataProvider('nonLiveStates')]
    public function settlementCannotBeSuspendedOnANonLiveOrder(OrderState $state): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Settlement can only be suspended on a live (placed or partially paid) order.');

        OrderPolicy::assertSettlementCanBeSuspended($state, false);
    }

    #[Test]
    public function settlementCannotBeSuspendedTwice(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Settlement is already suspended for this order.');

        OrderPolicy::assertSettlementCanBeSuspended(OrderState::Placed, true);
    }

    #[Test]
    public function anOrderWhoseSettlementIsSuspendedCannotExpire(): void
    {
        // Suspended settlement holds collection open: the deadline is stood down, and one that
        // fires before its saga hears of the suspension must not end the order.
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('An order cannot expire while its settlement is suspended; resume it first.');

        OrderPolicy::assertCanExpire(true);
    }

    #[Test]
    public function anOrderWhoseSettlementIsNotSuspendedCanExpire(): void
    {
        OrderPolicy::assertCanExpire(false);
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    #[DataProvider('liveStates')]
    public function settlementCanBeResumedWhenSuspendedOnALiveOrder(OrderState $state): void
    {
        OrderPolicy::assertSettlementCanBeResumed($state, true);
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function settlementCannotBeResumedWhenNotSuspended(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Settlement is not suspended for this order.');

        OrderPolicy::assertSettlementCanBeResumed(OrderState::Placed, false);
    }

    #[Test]
    #[DataProvider('nonLiveStates')]
    public function settlementCannotBeResumedOnANonLiveOrder(OrderState $state): void
    {
        // The half that was missing: without it a cancelled or expired order could be resumed,
        // appending billing.order.settlement_resumed to a history that had already ended.
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Settlement can only be resumed on a live (placed or partially paid) order.');

        OrderPolicy::assertSettlementCanBeResumed($state, true);
    }

    // --- mark* ---

    #[Test]
    public function anOrderCanBeMarkedPartiallyPaidForASliceBelowTheDue(): void
    {
        OrderPolicy::assertCanBeMarkedPartiallyPaid(
            OrderState::Placed,
            $this->gbp(),
            Some(Money::of('100.00', 'GBP')),
            Money::of('40.00', 'GBP'),
        );
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function markingPartiallyPaidRejectsAnAllocationEqualToTheDue(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A partial allocation must be greater than zero and less than the amount due.');

        OrderPolicy::assertCanBeMarkedPartiallyPaid(
            OrderState::Placed,
            $this->gbp(),
            Some(Money::of('100.00', 'GBP')),
            Money::of('100.00', 'GBP'),
        );
    }

    #[Test]
    public function markingPartiallyPaidRejectsAnAllocationInAnotherCurrency(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('The allocation currency must match the order currency GBP.');

        OrderPolicy::assertCanBeMarkedPartiallyPaid(
            OrderState::Placed,
            $this->gbp(),
            Some(Money::of('100.00', 'GBP')),
            Money::of('40.00', 'EUR'),
        );
    }

    #[Test]
    public function markingPartiallyPaidRejectsAnIllegalTransition(): void
    {
        // A drafted order has no frozen amount due to be partially covered; the slice itself is valid.
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Cannot mark partially paid an order in the drafted state.');

        OrderPolicy::assertCanBeMarkedPartiallyPaid(
            OrderState::Drafted,
            $this->gbp(),
            Some(Money::of('100.00', 'GBP')),
            Money::of('40.00', 'GBP'),
        );
    }

    #[Test]
    #[DataProvider('fundedStates')]
    public function anOrderCanBeMarkedUnpaidFromEveryFundedState(OrderState $state): void
    {
        OrderPolicy::assertCanBeMarkedUnpaid($state);
        $this->expectNotToPerformAssertions();
    }

    /** @return iterable<string, array{OrderState}> */
    public static function fundedStates(): iterable
    {
        yield 'partially paid' => [OrderState::PartiallyPaid];
        yield 'paid' => [OrderState::Paid];
    }

    #[Test]
    public function markingUnpaidRejectsAnOrderThatWasNeverFunded(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Cannot mark unpaid an order in the placed state.');

        OrderPolicy::assertCanBeMarkedUnpaid(OrderState::Placed);
    }

    #[Test]
    public function anOrderCanBeMarkedPaidForTheFullDue(): void
    {
        OrderPolicy::assertCanBeMarkedPaid(
            OrderState::Placed,
            $this->gbp(),
            Some(Money::of('100.00', 'GBP')),
            Money::of('100.00', 'GBP'),
        );
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function markingPaidRejectsAnAllocationInAnotherCurrencyBeforeTheTransition(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('The allocation currency must match the order currency GBP.');

        OrderPolicy::assertCanBeMarkedPaid(
            OrderState::Placed,
            $this->gbp(),
            Some(Money::of('100.00', 'GBP')),
            Money::of('100.00', 'EUR'),
        );
    }

    #[Test]
    public function markingPaidRejectsAnIllegalTransition(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Cannot mark paid an order in the drafted state.');

        OrderPolicy::assertCanBeMarkedPaid(OrderState::Drafted, $this->gbp(), None(), Money::of('100.00', 'GBP'));
    }

    #[Test]
    public function markingPaidRejectsAnAllocationThatIsNotTheFullDue(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Marking an order paid requires the allocation to equal the amount due exactly.');

        OrderPolicy::assertCanBeMarkedPaid(
            OrderState::Placed,
            $this->gbp(),
            Some(Money::of('100.00', 'GBP')),
            Money::of('99.00', 'GBP'),
        );
    }

    #[Test]
    public function anOrderCanBeMarkedPartiallyRefundedForASliceBelowThePaidTotal(): void
    {
        OrderPolicy::assertCanBeMarkedPartiallyRefunded(
            OrderState::Paid,
            $this->gbp(),
            Money::of('100.00', 'GBP'),
            Money::zero('GBP'),
            Money::of('40.00', 'GBP'),
        );
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function markingPartiallyRefundedRejectsARefundInAnotherCurrency(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('The refund currency must match the order currency GBP.');

        OrderPolicy::assertCanBeMarkedPartiallyRefunded(
            OrderState::Paid,
            $this->gbp(),
            Money::of('100.00', 'GBP'),
            Money::zero('GBP'),
            Money::of('40.00', 'EUR'),
        );
    }

    #[Test]
    public function markingPartiallyRefundedRejectsAnIllegalTransition(): void
    {
        // Nothing was paid on a placed order, so there is nothing to refund part of.
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Cannot mark partially refunded an order in the placed state.');

        OrderPolicy::assertCanBeMarkedPartiallyRefunded(
            OrderState::Placed,
            $this->gbp(),
            Money::of('100.00', 'GBP'),
            Money::zero('GBP'),
            Money::of('40.00', 'GBP'),
        );
    }

    #[Test]
    public function markingPartiallyRefundedRejectsARefundOfThePaidTotal(): void
    {
        // Refunding the whole paid total is a full refund, which has its own command and state.
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('A partial refund must be greater than zero and less than the paid total.');

        OrderPolicy::assertCanBeMarkedPartiallyRefunded(
            OrderState::Paid,
            $this->gbp(),
            Money::of('100.00', 'GBP'),
            Money::zero('GBP'),
            Money::of('100.00', 'GBP'),
        );
    }

    #[Test]
    public function aPartiallyRefundedOrderTakesAFurtherPartialRefund(): void
    {
        OrderPolicy::assertCanBeMarkedPartiallyRefunded(
            OrderState::PartiallyRefunded,
            $this->gbp(),
            Money::of('100.00', 'GBP'),
            Money::of('40.00', 'GBP'),
            Money::of('70.00', 'GBP'),
        );
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function aCompletedOrderCanBeRefunded(): void
    {
        OrderPolicy::assertCanBeMarkedRefunded(
            OrderState::Completed,
            $this->gbp(),
            Money::of('100.00', 'GBP'),
            Money::zero('GBP'),
            Money::of('100.00', 'GBP'),
        );
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function aPartiallyPaidOrderCannotBeMarkedPartiallyRefunded(): void
    {
        // A refund of part of what a partially paid order received takes its funding back;
        // it is a paid-state change, not a refund state.
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Cannot mark partially refunded an order in the partially_paid state.');

        OrderPolicy::assertCanBeMarkedPartiallyRefunded(
            OrderState::PartiallyPaid,
            $this->gbp(),
            Money::of('40.00', 'GBP'),
            Money::zero('GBP'),
            Money::of('10.00', 'GBP'),
        );
    }

    #[Test]
    public function anOrderCanBeMarkedRefundedForTheFullPaidTotal(): void
    {
        OrderPolicy::assertCanBeMarkedRefunded(
            OrderState::Paid,
            $this->gbp(),
            Money::of('100.00', 'GBP'),
            Money::zero('GBP'),
            Money::of('100.00', 'GBP'),
        );
        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function markingRefundedRejectsARefundThatIsNotTheFullPaidTotal(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Marking an order refunded requires the refund to equal the paid total exactly.');

        OrderPolicy::assertCanBeMarkedRefunded(
            OrderState::Paid,
            $this->gbp(),
            Money::of('100.00', 'GBP'),
            Money::zero('GBP'),
            Money::of('99.00', 'GBP'),
        );
    }

    #[Test]
    public function markingRefundedRejectsARefundInAnotherCurrency(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('The refund currency must match the order currency GBP.');

        OrderPolicy::assertCanBeMarkedRefunded(
            OrderState::Paid,
            $this->gbp(),
            Money::of('100.00', 'GBP'),
            Money::zero('GBP'),
            Money::of('100.00', 'EUR'),
        );
    }

    #[Test]
    public function markingRefundedRejectsAnIllegalTransition(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Cannot mark refunded an order in the placed state.');

        OrderPolicy::assertCanBeMarkedRefunded(
            OrderState::Placed,
            $this->gbp(),
            Money::of('100.00', 'GBP'),
            Money::zero('GBP'),
            Money::of('100.00', 'GBP'),
        );
    }

    /** @return iterable<string, array{OrderState}> */
    public static function liveStates(): iterable
    {
        yield 'placed' => [OrderState::Placed];
        yield 'partially paid' => [OrderState::PartiallyPaid];
    }

    /** @return iterable<string, array{OrderState}> */
    public static function nonLiveStates(): iterable
    {
        foreach (OrderState::cases() as $state) {
            if ($state === OrderState::Placed || $state === OrderState::PartiallyPaid) {
                continue;
            }

            yield $state->value => [$state];
        }
    }

    private function line(string $total, string $currency = 'GBP', string $id = 'line-1'): OrderLine
    {
        return new OrderLine(
            LineId::fromString($id),
            None(),
            'Widget',
            1,
            Money::of($total, $currency),
            [],
            [],
            Money::of($total, $currency),
        );
    }

    private function taxedLine(string $total, string $net, string $code, string $tax): OrderLine
    {
        return new OrderLine(
            LineId::fromString('line-taxed'),
            None(),
            'Widget',
            1,
            Money::of($net, 'GBP'),
            [],
            [new TaxLine($code, $code, TaxTreatment::Exclusive, Money::of($tax, 'GBP'))],
            Money::of($total, 'GBP'),
        );
    }

    /**
     * @return array<string, OrderLine>
     */
    private function lines(OrderLine ...$lines): array
    {
        $keyed = [];

        foreach ($lines as $line) {
            $keyed[$line->lineId->value] = $line;
        }

        return $keyed;
    }

    private function discount(string $amount, string $currency = 'GBP'): DiscountSnapshot
    {
        return new DiscountSnapshot(None(), 'Discount', DiscountKind::Fixed, Money::of($amount, $currency));
    }

    private function gbp(): Currency
    {
        return Money::of('0.00', 'GBP')->getCurrency();
    }
}
