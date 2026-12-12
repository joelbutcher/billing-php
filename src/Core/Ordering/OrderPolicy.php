<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ordering;

use Brick\Money\Currency;
use Brick\Money\Money;
use DomainException;
use JoelButcher\Billing\Contracts\Ordering\DiscountSnapshot;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Ordering\OrderState;
use Psl\Iter;
use Psl\Vec;
use Superscript\Monads\Option\Option;

/**
 * The complete precondition for each command on an Order.
 *
 * Each method answers one question: may this command run against the order as
 * it stands? It returns if so, and throws a `DomainException` saying why not if
 * it may not; {@see self::priceForPlacement()} also returns the totals placement
 * freezes. The narrower rules live in {@see OrderMutationPolicy},
 * {@see OrderAllocationPolicy}, {@see OrderLifecycle} and {@see OrderPricing};
 * this class composes them so an aggregate's command method is one check
 * followed by the events it records:
 *
 * ```php
 * OrderPolicy::assertLineCanBeRemoved($this->state, $this->lines, $lineId);
 *
 * $this->recordThat(new OrderLineRemoved($lineId));
 * ```
 *
 * Always call the check before recording anything. A refusal must leave the
 * aggregate untouched: an event recorded on a path that then throws would be
 * written into the order's permanent history.
 */
final class OrderPolicy
{
    private const string AMOUNT_DUE_ABSENT = 'the amount due is frozen at placement and present for every allocation state';

    /**
     * @param array<string, OrderLine> $existingLines
     */
    public static function assertLineCanBeAdded(
        OrderState $state,
        OrderOrigin $origin,
        Currency $currency,
        array $existingLines,
        OrderLine $line,
    ): void {
        OrderMutationPolicy::assertDrafted($state, 'add a line to');

        if (Iter\contains_key($existingLines, $line->lineId->value)) {
            throw new DomainException("Order line {$line->lineId->value} already exists; use adjustLine to change it.");
        }

        OrderMutationPolicy::assertLineAllowed($line, $origin, $currency);
    }

    /**
     * @param array<string, OrderLine> $existingLines
     */
    public static function assertLineCanBeRemoved(OrderState $state, array $existingLines, LineId $lineId): void
    {
        OrderMutationPolicy::assertDrafted($state, 'remove a line from');

        if (!Iter\contains_key($existingLines, $lineId->value)) {
            throw new DomainException("Order line {$lineId->value} does not exist and cannot be removed.");
        }
    }

    /**
     * @param array<string, OrderLine> $existingLines
     */
    public static function assertLineCanBeAdjusted(
        OrderState $state,
        OrderOrigin $origin,
        Currency $currency,
        array $existingLines,
        OrderLine $line,
    ): void {
        OrderMutationPolicy::assertDrafted($state, 'adjust a line on');

        if (!Iter\contains_key($existingLines, $line->lineId->value)) {
            throw new DomainException("Order line {$line->lineId->value} does not exist and cannot be adjusted.");
        }

        OrderMutationPolicy::assertLineAllowed($line, $origin, $currency);
    }

    public static function assertDiscountCanBeApplied(
        OrderState $state,
        Currency $currency,
        DiscountSnapshot $discount,
    ): void {
        OrderMutationPolicy::assertDrafted($state, 'apply a discount to');
        OrderMutationPolicy::assertCurrencyMatches($currency, $discount->appliedAmount->getCurrency(), 'discount');
    }

    /**
     * Check the order can be placed and return what placement freezes.
     *
     * The result carries two sets of totals. The first is for `billing.order.placed`: the
     * amount due and the tax inside it, which the Ledger needs separately because
     * tax is a liability from the moment of supply and must never reach revenue.
     * The second is any excess owed back to the customer, with the tax inside
     * that, for `billing.order.netted_to_credit`; it is zero for an ordinary sale.
     *
     * A corrective document (a recurring invoice, an adjustment or a credit note)
     * that nets below zero places at zero and raises the difference as credit
     * rather than being refused; a fresh sale that nets below zero is refused.
     * {@see OrderNettingPolicy} explains that split and which side carries the tax.
     *
     * @param array<string, OrderLine> $lines
     * @param list<DiscountSnapshot>   $discounts
     */
    public static function priceForPlacement(
        OrderState $state,
        OrderOrigin $origin,
        array $lines,
        array $discounts,
    ): PlacementPricing {
        OrderLifecycle::transitionTo($state, OrderState::Placed, 'place');

        $priced = Vec\values($lines);

        if ($priced === []) {
            throw new DomainException('An order must have at least one line before it can be placed.');
        }

        // Before netting: a corrective document nets a negative total to credit, and only
        // this guard keeps a discount out of that credit.
        OrderPricing::assertDiscountsWithinCharges($priced, $discounts);

        $pricing = OrderNettingPolicy::split($origin, OrderPricing::amountDue($priced, $discounts));

        // Applied to what placement freezes, not to the document: a netted document
        // freezes zero gross with either no codes or codes summing below zero, and
        // both have a non-negative net, so only a non-negative document can fail here.
        // With discounts bounded by the charges, that takes credit lines as well: they
        // can bring the net below the tax a charge still carries.
        OrderPricing::assertTaxDoesNotExceedTheAmountDue($pricing->totals);

        return $pricing;
    }

    public static function assertPaymentDeadlineCanBeSet(OrderState $state): void
    {
        if (!$state->isLive()) {
            throw new DomainException('A payment deadline can only be set on a placed or partially paid order.');
        }
    }

    /**
     * A suspended order's collection is held open, so it cannot lapse. A payment deadline that
     * fires before its saga has stood it down for the suspension is refused here, and you resume
     * the order before expiring it yourself.
     */
    public static function assertCanExpire(bool $settlementSuspended): void
    {
        if ($settlementSuspended) {
            throw new DomainException('An order cannot expire while its settlement is suspended; resume it first.');
        }
    }

    public static function assertSettlementCanBeSuspended(OrderState $state, bool $settlementSuspended): void
    {
        if (!$state->isLive()) {
            throw new DomainException('Settlement can only be suspended on a live (placed or partially paid) order.');
        }

        if ($settlementSuspended) {
            throw new DomainException('Settlement is already suspended for this order.');
        }
    }

    /**
     * The mirror of {@see self::assertSettlementCanBeSuspended()}: only a live order can have its
     * settlement resumed. Cancelling or expiring an order does not clear a hold, so without this
     * check a hold left on an ended order could still be resumed, appending
     * `billing.order.settlement_resumed` to history that has already closed.
     */
    public static function assertSettlementCanBeResumed(OrderState $state, bool $settlementSuspended): void
    {
        if (!$state->isLive()) {
            throw new DomainException('Settlement can only be resumed on a live (placed or partially paid) order.');
        }

        if (!$settlementSuspended) {
            throw new DomainException('Settlement is not suspended for this order.');
        }
    }

    /**
     * @param Option<Money> $amountDue
     */
    public static function assertCanBeMarkedPartiallyPaid(
        OrderState $state,
        Currency $currency,
        Option $amountDue,
        Money $allocated,
    ): void {
        OrderMutationPolicy::assertCurrencyMatches($currency, $allocated->getCurrency(), 'allocation');
        OrderLifecycle::transitionTo($state, OrderState::PartiallyPaid, 'mark partially paid');
        OrderAllocationPolicy::assertPartialAllocation($amountDue->expect(self::AMOUNT_DUE_ABSENT), $allocated);
    }

    /**
     * @param Option<Money> $amountDue
     */
    public static function assertCanBeMarkedPaid(
        OrderState $state,
        Currency $currency,
        Option $amountDue,
        Money $allocated,
    ): void {
        OrderMutationPolicy::assertCurrencyMatches($currency, $allocated->getCurrency(), 'allocation');
        OrderLifecycle::transitionTo($state, OrderState::Paid, 'mark paid');
        OrderAllocationPolicy::assertFullAllocation($amountDue->expect(self::AMOUNT_DUE_ABSENT), $allocated);
    }

    /**
     * For an order whose every allocation has been reversed. Only the lifecycle is
     * checked: the allocated amount is zero by definition, so there is no amount or
     * currency to compare. Zero is not a partial allocation, which is why this is a
     * command of its own rather than {@see self::assertCanBeMarkedPartiallyPaid()}
     * with nothing allocated.
     */
    public static function assertCanBeMarkedUnpaid(OrderState $state): void
    {
        OrderLifecycle::assertCanReverseAllocation($state);
    }

    /**
     * `$refunded` is the order's running refunded total, including this refund.
     *
     * @param Money $funded what the order was last marked funded, paid in full when it reached a refund state
     * @param Money $alreadyRefunded the running refunded total the order last recorded
     */
    public static function assertCanBeMarkedPartiallyRefunded(
        OrderState $state,
        Currency $currency,
        Money $funded,
        Money $alreadyRefunded,
        Money $refunded,
    ): void {
        OrderMutationPolicy::assertCurrencyMatches($currency, $refunded->getCurrency(), 'refund');
        OrderLifecycle::transitionTo($state, OrderState::PartiallyRefunded, 'mark partially refunded');
        OrderAllocationPolicy::assertPartialRefund($funded, $alreadyRefunded, $refunded);
    }

    /**
     * `$refunded` is the order's running refunded total, including this refund.
     *
     * @param Money $funded what the order was last marked funded, paid in full when it reached a refund state
     * @param Money $alreadyRefunded the running refunded total the order last recorded
     */
    public static function assertCanBeMarkedRefunded(
        OrderState $state,
        Currency $currency,
        Money $funded,
        Money $alreadyRefunded,
        Money $refunded,
    ): void {
        OrderMutationPolicy::assertCurrencyMatches($currency, $refunded->getCurrency(), 'refund');
        OrderLifecycle::transitionTo($state, OrderState::Refunded, 'mark refunded');
        OrderAllocationPolicy::assertFullRefund($funded, $alreadyRefunded, $refunded);
    }
}
