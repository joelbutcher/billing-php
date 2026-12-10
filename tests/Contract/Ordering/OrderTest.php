<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Contract\Ordering;

use Brick\DateTime\Instant;
use Brick\Money\Currency;
use Brick\Money\Money;
use DomainException;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\InMemoryMessageRepository;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ordering\CreditableLine;
use JoelButcher\Billing\Contracts\Ordering\CreditableTax;
use JoelButcher\Billing\Contracts\Ordering\CreditedLine;
use JoelButcher\Billing\Contracts\Ordering\DiscountKind;
use JoelButcher\Billing\Contracts\Ordering\DiscountSnapshot;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Ordering\OrderState;
use JoelButcher\Billing\Contracts\Ordering\OrderTotals;
use JoelButcher\Billing\Contracts\Ordering\RelievingDocument;
use JoelButcher\Billing\Contracts\Ordering\TaxLine;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Ordering\TaxTreatment;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Shared\CustomerId;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use JoelButcher\Billing\Core\Ordering\Command\DraftOrder;
use JoelButcher\Billing\Core\Ordering\CreditNotePolicy;
use JoelButcher\Billing\Core\Ordering\Event\OrderCancelled;
use JoelButcher\Billing\Core\Ordering\Event\OrderCompleted;
use JoelButcher\Billing\Core\Ordering\Event\OrderCreditLineAdded;
use JoelButcher\Billing\Core\Ordering\Event\OrderDiscountApplied;
use JoelButcher\Billing\Core\Ordering\Event\OrderDrafted;
use JoelButcher\Billing\Core\Ordering\Event\OrderExpired;
use JoelButcher\Billing\Core\Ordering\Event\OrderLineAdded;
use JoelButcher\Billing\Core\Ordering\Event\OrderLineAdjusted;
use JoelButcher\Billing\Core\Ordering\Event\OrderLineCredited;
use JoelButcher\Billing\Core\Ordering\Event\OrderLineRemoved;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedPaid;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedPartiallyPaid;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedPartiallyRefunded;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedRefunded;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedUnpaid;
use JoelButcher\Billing\Core\Ordering\Event\OrderNettedToCredit;
use JoelButcher\Billing\Core\Ordering\Event\OrderPaymentDeadlineSet;
use JoelButcher\Billing\Core\Ordering\Event\OrderPlaced;
use JoelButcher\Billing\Core\Ordering\Event\OrderSettlementResumed;
use JoelButcher\Billing\Core\Ordering\Event\OrderSettlementSuspended;
use JoelButcher\Billing\Infra\Ordering\Order;
use JoelButcher\Billing\Testing\Scenario\AggregateScenario;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function Superscript\Monads\Option\None;

#[CoversNothing]
final class OrderTest extends TestCase
{
    /**
     * Every scenario replays from `OrderDrafted`. `draft()` records that fact, so an
     * empty stream is not a freshly drafted order — it is no order at all.
     *
     * @return AggregateScenario<Order>
     */
    private static function scenario(string $id = 'order-1'): AggregateScenario
    {
        return AggregateScenario::for(Order::class, OrderId::fromString($id));
    }

    private static function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }

    // --- Prior facts, for replay ------------------------------------------

    #[Test]
    public function aCreditLineIsBoundedByWhatTheOriginalLineHasLeftToCredit(): void
    {
        self::scenario()
            ->given(self::drafted(OrderOrigin::CreditNote))
            ->when(static fn(Order $order) => $order->creditLine(
                LineId::fromString('credit-1'),
                self::creditable(credited: '30.00'),
                self::gbp('70.01'),
                [],
                'Over-credit',
            ))
            ->thenFailsWith(DomainException::class, 'more than the 70.00 GBP still creditable');
    }

    #[Test]
    public function aCreditLineRecordsTheTaxYouSupply(): void
    {
        self::scenario()
            ->given(self::drafted(OrderOrigin::CreditNote))
            ->when(static fn(Order $order) => $order->creditLine(
                LineId::fromString('credit-1'),
                self::creditable(),
                self::gbp('25.00'),
                [new TaxTotal('VAT_STD', self::gbp('4.99'))],
                'Returned goods',
            ))
            // The tax is the consumer's figure, not 20% of the net: the core records
            // what it is handed once the position can bear it.
            ->then(
                new OrderCreditLineAdded(
                    CreditNotePolicy::creditLine(
                        OrderState::Drafted,
                        OrderOrigin::CreditNote,
                        Currency::of('GBP'),
                        LineId::fromString('credit-1'),
                        self::creditable(),
                        self::gbp('25.00'),
                        [new TaxTotal('VAT_STD', self::gbp('4.99'))],
                        'Returned goods',
                    ),
                    self::creditable()->credits,
                ),
            );
    }

    #[Test]
    public function creditLinesAgainstTheSameOriginalLineAccumulateAndCannotExceedItsCapacity(): void
    {
        // A caller that re-supplies the same stale position twice (credited: 0.00
        // both times) must not be able to double-credit a line — the aggregate's own
        // record of the first credit closes the gap the caller's staleness leaves.
        self::scenario()
            ->given(
                self::drafted(OrderOrigin::CreditNote),
                new OrderCreditLineAdded(
                    CreditNotePolicy::creditLine(
                        OrderState::Drafted,
                        OrderOrigin::CreditNote,
                        Currency::of('GBP'),
                        LineId::fromString('credit-1'),
                        self::creditable(),
                        self::gbp('100.00'),
                        [new TaxTotal('VAT_STD', self::gbp('20.00'))],
                        'First credit',
                    ),
                    self::creditable()->credits,
                ),
            )
            ->when(static fn(Order $order) => $order->creditLine(
                LineId::fromString('credit-2'),
                self::creditable(),
                self::gbp('100.00'),
                [],
                'Second credit, same stale position',
            ))
            ->thenFailsWith(DomainException::class, 'more than the 0.00 GBP still creditable');
    }

    #[Test]
    public function creditLinesAddOnTopOfACallerSuppliedBaselineRatherThanReplacingIt(): void
    {
        // The caller's baseline (credited: 30.00, from outside this stream) survives
        // alongside whatever this stream has itself recorded (40.00) — the two add,
        // leaving 30.00 still creditable of the 100.00 charged.
        self::scenario()
            ->given(
                self::drafted(OrderOrigin::CreditNote),
                new OrderCreditLineAdded(
                    CreditNotePolicy::creditLine(
                        OrderState::Drafted,
                        OrderOrigin::CreditNote,
                        Currency::of('GBP'),
                        LineId::fromString('credit-1'),
                        self::creditable(),
                        self::gbp('40.00'),
                        [new TaxTotal('VAT_STD', self::gbp('8.00'))],
                        'First credit',
                    ),
                    self::creditable()->credits,
                ),
            )
            ->when(static fn(Order $order) => $order->creditLine(
                LineId::fromString('credit-2'),
                self::creditable(credited: '30.00'),
                self::gbp('30.01'),
                [],
                'Over by a penny',
            ))
            ->thenFailsWith(DomainException::class, 'more than the 30.00 GBP still creditable');
    }

    #[Test]
    public function aCreditsTaxIsBoundedByWhatSiblingCreditsLeftInItsBucket(): void
    {
        // The stale position says 20.00 of tax is left; the first credit on this
        // order already took 15.00 of it, so 6.00 more is refused.
        self::scenario()
            ->given(
                self::drafted(OrderOrigin::CreditNote),
                new OrderCreditLineAdded(
                    CreditNotePolicy::creditLine(
                        OrderState::Drafted,
                        OrderOrigin::CreditNote,
                        Currency::of('GBP'),
                        LineId::fromString('credit-1'),
                        self::creditable(),
                        self::gbp('40.00'),
                        [new TaxTotal('VAT_STD', self::gbp('15.00'))],
                        'First credit',
                    ),
                    self::creditable()->credits,
                ),
            )
            ->when(static fn(Order $order) => $order->creditLine(
                LineId::fromString('credit-2'),
                self::creditable(),
                self::gbp('10.00'),
                [new TaxTotal('VAT_STD', self::gbp('6.00'))],
                'Second credit, same stale position',
            ))
            ->thenFailsWith(DomainException::class, 'more than the 5.00 GBP still creditable under it');
    }

    #[Test]
    public function aCreditThatClearsTheLineMustClearTheTaxSiblingCreditsLeft(): void
    {
        self::scenario()
            ->given(
                self::drafted(OrderOrigin::CreditNote),
                new OrderCreditLineAdded(
                    CreditNotePolicy::creditLine(
                        OrderState::Drafted,
                        OrderOrigin::CreditNote,
                        Currency::of('GBP'),
                        LineId::fromString('credit-1'),
                        self::creditable(),
                        self::gbp('40.00'),
                        [new TaxTotal('VAT_STD', self::gbp('8.00'))],
                        'First credit',
                    ),
                    self::creditable()->credits,
                ),
            )
            ->when(static fn(Order $order) => $order->creditLine(
                LineId::fromString('credit-2'),
                self::creditable(),
                self::gbp('60.00'),
                [new TaxTotal('VAT_STD', self::gbp('11.99'))],
                'The rest',
            ))
            ->thenFailsWith(DomainException::class, 'would leave 0.01 GBP of tax under VAT_STD uncredited');
    }

    #[Test]
    public function onlyACorrectiveDocumentCanCarryACreditLine(): void
    {
        self::scenario()
            ->given(self::drafted(OrderOrigin::Checkout))
            ->when(static fn(Order $order) => $order->creditLine(
                LineId::fromString('credit-1'),
                self::creditable(),
                self::gbp('25.00'),
                [],
                'On a fresh sale',
            ))
            ->thenFailsWith(DomainException::class, 'only a corrective document');
    }

    // --- Relief recorded on the original order ----------------------------

    #[Test]
    public function theOriginalOrderRecordsAReliefThatFitsItsLine(): void
    {
        self::scenario()
            ->given(...self::taxedPlacedFacts())
            ->when(static fn(Order $order) => $order->recordLineCredit(
                LineId::fromString('line-1'),
                self::gbp('40.00'),
                [new TaxTotal('VAT', self::gbp('8.00'))],
                self::note('note-1'),
            ))
            ->then(
                new OrderLineCredited(
                    LineId::fromString('line-1'),
                    self::gbp('40.00'),
                    [new TaxTotal('VAT', self::gbp('8.00'))],
                    self::note('note-1'),
                ),
            )
            ->andState(static function (Order $order): void {
                $position = $order->creditPosition(LineId::fromString('line-1'));

                self::assertTrue($position->creditedNet->isEqualTo(self::gbp('40.00')));
                self::assertTrue($position->taxes[0]->credited->isEqualTo(self::gbp('8.00')));
            });
    }

    #[Test]
    public function aLinesPositionIsItsChargeLessEveryReliefAtThePlacementTaxPoint(): void
    {
        self::scenario()
            ->given(...[
                ...self::taxedPlacedFacts(),
                new OrderLineCredited(
                    LineId::fromString('line-1'),
                    self::gbp('40.00'),
                    [new TaxTotal('VAT', self::gbp('8.00'))],
                    self::note('note-1'),
                ),
                new OrderLineCredited(
                    LineId::fromString('line-1'),
                    self::gbp('10.00'),
                    [new TaxTotal('VAT', self::gbp('2.00'))],
                    RelievingDocument::refund(RefundId::fromString('ref-1'), LineId::fromString('line-1')),
                ),
            ])
            ->thenState(static function (Order $order): void {
                $position = $order->creditPosition(LineId::fromString('line-1'));

                self::assertTrue($position->credits->order->equals(OrderId::fromString('order-1')));
                self::assertTrue($position->credits->taxPoint->isEqualTo(Instant::of(1000)));
                self::assertTrue($position->chargedNet->isEqualTo(self::gbp('100.00')));
                self::assertTrue($position->creditedNet->isEqualTo(self::gbp('50.00')));
                self::assertSame('VAT', $position->taxes[0]->code);
                self::assertTrue($position->taxes[0]->charged->isEqualTo(self::gbp('20.00')));
                self::assertTrue($position->taxes[0]->credited->isEqualTo(self::gbp('10.00')));
            });
    }

    #[Test]
    public function aCreditBuiltFromAStaleReadOfTheLineIsRefused(): void
    {
        // The second note was built from the position read before the first was
        // recorded; the original counts both, whatever the second was built from.
        self::scenario()
            ->given(...[
                ...self::taxedPlacedFacts(),
                new OrderLineCredited(
                    LineId::fromString('line-1'),
                    self::gbp('40.00'),
                    [new TaxTotal('VAT', self::gbp('8.00'))],
                    self::note('note-1'),
                ),
            ])
            ->when(static fn(Order $order) => $order->recordLineCredit(
                LineId::fromString('line-1'),
                self::gbp('100.00'),
                [new TaxTotal('VAT', self::gbp('20.00'))],
                self::note('note-2'),
            ))
            ->thenFailsWith(DomainException::class, 'more than the 60.00 GBP still creditable on it');
    }

    #[Test]
    public function aReliefOfMoreTaxThanTheLineHasLeftIsRefused(): void
    {
        self::scenario()
            ->given(...[
                ...self::taxedPlacedFacts(),
                new OrderLineCredited(
                    LineId::fromString('line-1'),
                    self::gbp('10.00'),
                    [new TaxTotal('VAT', self::gbp('15.00'))],
                    RelievingDocument::refund(RefundId::fromString('ref-1'), LineId::fromString('line-1')),
                ),
            ])
            ->when(static fn(Order $order) => $order->recordLineCredit(
                LineId::fromString('line-1'),
                self::gbp('10.00'),
                [new TaxTotal('VAT', self::gbp('5.01'))],
                self::note('note-1'),
            ))
            ->thenFailsWith(DomainException::class, 'more than the 5.00 GBP still creditable under it');
    }

    #[Test]
    public function aLineOfAnOrderNeverPlacedCannotBeRelieved(): void
    {
        self::scenario()
            ->given(self::drafted(), self::taxedLineAdded('line-1', '120.00', 'VAT', '20.00'))
            ->when(static fn(Order $order) => $order->recordLineCredit(
                LineId::fromString('line-1'),
                self::gbp('10.00'),
                [],
                self::note('note-1'),
            ))
            ->thenFailsWith(DomainException::class, 'an order that was never placed');
    }

    #[Test]
    public function aLineTheOrderNeverHadCannotBeRelieved(): void
    {
        self::scenario()
            ->given(...self::taxedPlacedFacts())
            ->when(static fn(Order $order) => $order->recordLineCredit(
                LineId::fromString('line-2'),
                self::gbp('10.00'),
                [],
                self::note('note-1'),
            ))
            ->thenFailsWith(DomainException::class, 'order order-1 has no such line');
    }

    #[Test]
    public function aCreditLineOfAnEarlierDocumentCannotItselfBeRelieved(): void
    {
        self::scenario()
            ->given(
                self::drafted(OrderOrigin::CreditNote),
                self::taxedLineAdded('line-1', '-12.00', 'VAT', '-2.00'),
                self::placed('0.00'),
            )
            ->when(static fn(Order $order) => $order->recordLineCredit(
                LineId::fromString('line-1'),
                self::gbp('10.00'),
                [],
                self::note('note-1'),
            ))
            ->thenFailsWith(DomainException::class, 'it is not a charge');
    }

    #[Test]
    public function aRedeliveredReliefRecordsNothing(): void
    {
        self::scenario()
            ->given(...[...self::taxedPlacedFacts(), self::creditedForty('note-1')])
            ->when(static fn(Order $order) => $order->recordLineCredit(
                LineId::fromString('line-1'),
                self::gbp('40.00'),
                [new TaxTotal('VAT', self::gbp('8.00'))],
                self::note('note-1'),
            ))
            ->thenNothingHappened()
            ->andState(static fn(Order $order) => self::assertTrue(
                $order->creditPosition(LineId::fromString('line-1'))->creditedNet->isEqualTo(self::gbp('40.00')),
            ));
    }

    #[Test]
    public function aRetriedHandlerReadsThePositionBeforeItsOwnDocument(): void
    {
        self::scenario()
            ->given(...[...self::taxedPlacedFacts(), self::creditedForty('note-1')])
            ->thenState(static function (Order $order): void {
                $position = $order->creditPosition(LineId::fromString('line-1'), self::note('note-1'));

                self::assertTrue($position->creditedNet->isZero());
                self::assertTrue(
                    $order->creditPosition(LineId::fromString('line-1'))->creditedNet->isEqualTo(self::gbp('40.00')),
                );
            });
    }

    #[Test]
    public function aDifferentReliefUnderAnIdentityAlreadyRecordedIsRefused(): void
    {
        self::scenario()
            ->given(...[...self::taxedPlacedFacts(), self::creditedForty('note-1')])
            ->when(static fn(Order $order) => $order->recordLineCredit(
                LineId::fromString('line-1'),
                self::gbp('30.00'),
                [new TaxTotal('VAT', self::gbp('6.00'))],
                self::note('note-1'),
            ))
            ->thenFailsWith(InvalidArgumentException::class, 'already recorded with different amounts');
    }

    #[Test]
    public function twoCreditLinesOfOneNoteAgainstOneLineAreTwoReliefs(): void
    {
        self::scenario()
            ->given(...[...self::taxedPlacedFacts(), self::creditedForty('note-1')])
            ->when(static fn(Order $order) => $order->recordLineCredit(
                LineId::fromString('line-1'),
                self::gbp('40.00'),
                [new TaxTotal('VAT', self::gbp('8.00'))],
                self::note('note-1', 'credit-2'),
            ))
            ->then(
                new OrderLineCredited(
                    LineId::fromString('line-1'),
                    self::gbp('40.00'),
                    [new TaxTotal('VAT', self::gbp('8.00'))],
                    self::note('note-1', 'credit-2'),
                ),
            )
            ->andState(static fn(Order $order) => self::assertTrue(
                $order->creditPosition(LineId::fromString('line-1'))->creditedNet->isEqualTo(self::gbp('80.00')),
            ));
    }

    #[Test]
    public function aLineOfACancelledOrderCannotBeRelieved(): void
    {
        self::scenario()
            ->given(...[...self::taxedPlacedFacts(), new OrderCancelled()])
            ->when(static fn(Order $order) => $order->recordLineCredit(
                LineId::fromString('line-1'),
                self::gbp('10.00'),
                [],
                self::note('note-1'),
            ))
            ->thenFailsWith(DomainException::class, 'Cannot credit a line of an order that was cancelled.');
    }

    #[Test]
    public function aLineOfAnExpiredOrderCannotBeRelieved(): void
    {
        self::scenario()
            ->given(...[...self::taxedPlacedFacts(), new OrderExpired(Instant::of(2000))])
            ->when(static fn(Order $order) => $order->recordLineCredit(
                LineId::fromString('line-1'),
                self::gbp('10.00'),
                [],
                self::note('note-1'),
            ))
            ->thenFailsWith(DomainException::class, 'Cannot credit a line of an order that was expired.');
    }

    private static function creditedForty(string $note): OrderLineCredited
    {
        return new OrderLineCredited(
            LineId::fromString('line-1'),
            self::gbp('40.00'),
            [new TaxTotal('VAT', self::gbp('8.00'))],
            self::note($note),
        );
    }

    /**
     * A placed checkout with one line of 120.00, 20.00 of it VAT.
     *
     * @return list<object>
     */
    private static function taxedPlacedFacts(): array
    {
        return [self::drafted(), self::taxedLineAdded('line-1', '120.00', 'VAT', '20.00'), self::placed('120.00')];
    }

    private static function note(string $id, string $creditLine = 'credit-1'): RelievingDocument
    {
        return RelievingDocument::creditNote(OrderId::fromString($id), LineId::fromString($creditLine));
    }

    private static function creditable(string $credited = '0.00'): CreditableLine
    {
        return new CreditableLine(
            new CreditedLine(OrderId::fromString('order-1'), LineId::fromString('line-1'), Instant::of(1_700_000_000)),
            self::gbp('100.00'),
            self::gbp($credited),
            [new CreditableTax('VAT_STD', self::gbp('20.00'), self::gbp('0.00'))],
        );
    }

    private static function drafted(OrderOrigin $origin = OrderOrigin::Checkout, string $currency = 'GBP'): OrderDrafted
    {
        return new OrderDrafted(CustomerId::fromString('cust-1'), $origin, Currency::of($currency));
    }

    private static function lineAdded(
        string $id,
        string $unit,
        ?string $total = null,
        string $currency = 'GBP',
    ): OrderLineAdded {
        return new OrderLineAdded(self::line($id, $unit, $total, $currency));
    }

    /**
     * A line whose total carries `$tax` of `$code` inclusively — signed the way
     * the total is, so a credit line carries negative tax.
     */
    private static function taxedLineAdded(string $id, string $total, string $code, string $tax): OrderLineAdded
    {
        return new OrderLineAdded(
            new OrderLine(
                LineId::fromString($id),
                None(),
                'Widget',
                1,
                self::gbp($total),
                [],
                [new TaxLine($code, $code, TaxTreatment::Inclusive, self::gbp($tax))],
                self::gbp($total),
            ),
        );
    }

    private static function placed(string $amountDue = '42.00'): OrderPlaced
    {
        return new OrderPlaced(new OrderTotals(self::gbp($amountDue), []), Instant::of(1000));
    }

    /**
     * A drafted Checkout order with a single 42.00 line, priced and frozen at
     * placement — the prior stream every post-placement scenario replays.
     *
     * @return list<object>
     */
    private static function placedFacts(): array
    {
        return [self::drafted(), self::lineAdded('line-1', '42.00'), self::placed()];
    }

    /**
     * @return list<object>
     */
    private static function paidFacts(): array
    {
        return [...self::placedFacts(), new OrderMarkedPaid(self::gbp('42.00'))];
    }

    private static function line(string $id, string $unit, ?string $total = null, string $currency = 'GBP'): OrderLine
    {
        return new OrderLine(
            LineId::fromString($id),
            None(),
            'Widget',
            1,
            Money::of($unit, $currency),
            [],
            [],
            Money::of($total ?? $unit, $currency),
        );
    }

    private static function orderDiscount(string $amount, string $currency = 'GBP'): DiscountSnapshot
    {
        return new DiscountSnapshot(None(), 'Discount', DiscountKind::Fixed, Money::of($amount, $currency));
    }

    /**
     * Compared with `isEqualTo()` rather than by value object identity, so the amount
     * due is judged on its value and not on the scale the pricing arithmetic left.
     */
    private static function assertAmountDue(Order $order, Money $expected): void
    {
        self::assertTrue(
            $expected->isEqualTo($order->amountDue()->expect('a placed order has a frozen amount due')),
            "Expected an amount due of {$expected}.",
        );
    }

    // --- Drafting ---------------------------------------------------------

    #[Test]
    public function draftingOpensAnOrderInTheDraftedState(): void
    {
        // This also anchors `self::drafted()`: every scenario in this file opens by
        // replaying that helper, so if it ever drifts from what `draft()` records, this
        // test fails rather than every other one quietly weakening.
        self::scenario()
            ->whenCreating(static fn(): Order => self::draftedOrder())
            ->then(self::drafted())
            ->andState(static function (Order $order): void {
                self::assertSame(OrderState::Drafted, $order->state());
                self::assertTrue($order->aggregateRootId()->equals(OrderId::fromString('order-1')));
                self::assertTrue($order->amountDue()->isNone());
            });
    }

    #[Test]
    public function aLineCanBeAddedWhileDrafted(): void
    {
        self::scenario()
            ->given(self::drafted())
            ->when(static fn(Order $order) => $order->addLine(self::line('line-1', '20.00')))
            ->then(new OrderLineAdded(self::line('line-1', '20.00')));
    }

    #[Test]
    public function aLineCanBeRemovedWhileDrafted(): void
    {
        self::scenario()
            ->given(self::drafted(), self::lineAdded('line-1', '20.00'), self::lineAdded('line-2', '30.00'))
            ->when(static fn(Order $order) => $order->removeLine(LineId::fromString('line-2')))
            ->then(new OrderLineRemoved(LineId::fromString('line-2')));
    }

    #[Test]
    public function lineMutationsWhileDraftedAreFoldedIntoThePriceAtPlacement(): void
    {
        // The replay is the point: added, removed and adjusted lines all reach placement
        // through their `apply*` folds, and only the surviving 25.00 line is priced.
        self::scenario()
            ->given(
                self::drafted(),
                self::lineAdded('line-1', '20.00'),
                self::lineAdded('line-2', '30.00'),
                new OrderLineRemoved(LineId::fromString('line-2')),
                new OrderLineAdjusted(self::line('line-1', '25.00')),
            )
            ->when(static fn(Order $order) => $order->place(Instant::of(1000)))
            ->then(self::placed('25.00'))
            ->andState(static fn(Order $order) => self::assertAmountDue($order, self::gbp('25.00')));
    }

    #[Test]
    public function aLineInADifferentCurrencyToTheOrderIsRejected(): void
    {
        self::scenario()
            ->given(self::drafted(currency: 'GBP'))
            ->when(static fn(Order $order) => $order->addLine(self::line('line-1', '20.00', '20.00', 'USD')))
            ->thenFailsWith(DomainException::class, 'The order line currency must match the order currency GBP.');
    }

    #[Test]
    public function linesAreImmutableOncePlaced(): void
    {
        self::scenario()
            ->given(...self::placedFacts())
            ->when(static fn(Order $order) => $order->addLine(self::line('line-2', '5.00')))
            ->thenFailsWith(DomainException::class, 'Cannot add a line to an order in the placed state')
            // The refusal froze nothing new: the price set at placement still stands.
            ->andState(static fn(Order $order) => self::assertAmountDue($order, self::gbp('42.00')));
    }

    #[Test]
    public function removingALineOncePlacedIsRejected(): void
    {
        self::scenario()
            ->given(...self::placedFacts())
            ->when(static fn(Order $order) => $order->removeLine(LineId::fromString('line-1')))
            ->thenFailsWith(DomainException::class, 'Cannot remove a line from an order in the placed state')
            ->andState(static fn(Order $order) => self::assertAmountDue($order, self::gbp('42.00')));
    }

    #[Test]
    public function adjustingAnUnknownLineIsRejected(): void
    {
        self::scenario()
            ->given(self::drafted(), self::lineAdded('line-1', '20.00'))
            ->when(static fn(Order $order) => $order->adjustLine(self::line('missing', '5.00')))
            ->thenFailsWith(DomainException::class, 'Order line missing does not exist and cannot be adjusted.');
    }

    #[Test]
    public function removingAnUnknownLineIsRejected(): void
    {
        self::scenario()
            ->given(self::drafted())
            ->when(static fn(Order $order) => $order->removeLine(LineId::fromString('missing')))
            ->thenFailsWith(DomainException::class, 'Order line missing does not exist and cannot be removed.');
    }

    #[Test]
    public function addingALineWithADuplicateIdIsRejected(): void
    {
        self::scenario()
            ->given(self::drafted(), self::lineAdded('line-1', '20.00'))
            ->when(static fn(Order $order) => $order->addLine(self::line('line-1', '30.00')))
            ->thenFailsWith(DomainException::class, 'Order line line-1 already exists; use adjustLine to change it.');
    }

    #[Test]
    public function adjustLineIsTheMutationPathForAnExistingLine(): void
    {
        self::scenario()
            ->given(self::drafted(), self::lineAdded('line-1', '20.00', '20.00'))
            ->when(static fn(Order $order) => $order->adjustLine(self::line('line-1', '25.00', '25.00')))
            ->then(new OrderLineAdjusted(self::line('line-1', '25.00', '25.00')));
    }

    #[Test]
    public function anAdjustedLineReplacesRatherThanDuplicatesTheOriginalAtPlacement(): void
    {
        // 25.00, not 45.00 — the adjustment folds over the line it names.
        self::scenario()
            ->given(
                self::drafted(),
                self::lineAdded('line-1', '20.00', '20.00'),
                new OrderLineAdjusted(self::line('line-1', '25.00', '25.00')),
            )
            ->when(static fn(Order $order) => $order->place(Instant::of(1000)))
            ->then(self::placed('25.00'))
            ->andState(static fn(Order $order) => self::assertAmountDue($order, self::gbp('25.00')));
    }

    #[Test]
    public function adjustingALineAfterPlacementIsRejected(): void
    {
        self::scenario()
            ->given(...self::placedFacts())
            ->when(static fn(Order $order) => $order->adjustLine(self::line('line-1', '5.00', '5.00')))
            ->thenFailsWith(DomainException::class, 'Cannot adjust a line on an order in the placed state')
            ->andState(static fn(Order $order) => self::assertAmountDue($order, self::gbp('42.00')));
    }

    #[Test]
    public function adjustingALineToADifferentCurrencyIsRejected(): void
    {
        self::scenario()
            ->given(self::drafted(currency: 'GBP'), self::lineAdded('line-1', '20.00', '20.00'))
            ->when(static fn(Order $order) => $order->adjustLine(self::line('line-1', '20.00', '20.00', 'USD')))
            ->thenFailsWith(DomainException::class, 'The order line currency must match the order currency GBP.');
    }

    #[Test]
    public function adjustingALineToASignedLineOnACheckoutOrderIsRejected(): void
    {
        self::scenario()
            ->given(self::drafted(OrderOrigin::Checkout), self::lineAdded('line-1', '20.00', '20.00'))
            ->when(static fn(Order $order) => $order->adjustLine(self::line('line-1', '-5.00', '-5.00')))
            ->thenFailsWith(
                DomainException::class,
                'Signed (negative) order lines are only permitted on corrective documents — a recurring invoice, an adjustment or a credit note.',
            );
    }

    // --- Discounts --------------------------------------------------------

    #[Test]
    public function applyingADiscountReducesTheAmountDue(): void
    {
        self::scenario()
            ->given(
                self::drafted(),
                self::lineAdded('line-1', '100.00', '100.00'),
                new OrderDiscountApplied(self::orderDiscount('10.00')),
            )
            ->when(static fn(Order $order) => $order->place(Instant::of(1000)))
            ->then(self::placed('90.00'))
            ->andState(static fn(Order $order) => self::assertAmountDue($order, self::gbp('90.00')));
    }

    #[Test]
    public function aDiscountInADifferentCurrencyIsRejected(): void
    {
        self::scenario()
            ->given(self::drafted(currency: 'GBP'))
            ->when(static fn(Order $order) => $order->applyDiscount(self::orderDiscount('10.00', 'USD')))
            ->thenFailsWith(DomainException::class, 'The discount currency must match the order currency GBP.');
    }

    // --- Placement --------------------------------------------------------

    #[Test]
    public function aSignedLineIsRejectedForACheckoutOrigin(): void
    {
        self::scenario()
            ->given(self::drafted(OrderOrigin::Checkout))
            ->when(static fn(Order $order) => $order->addLine(self::line('line-1', '-5.00', '-5.00')))
            ->thenFailsWith(
                DomainException::class,
                'Signed (negative) order lines are only permitted on corrective documents — a recurring invoice, an adjustment or a credit note.',
            );
    }

    #[Test]
    public function aSignedLineIsAcceptedForARecurringInvoiceThatNetsPositive(): void
    {
        self::scenario()
            ->given(
                self::drafted(OrderOrigin::RecurringInvoice),
                self::lineAdded('credit', '-15.00', '-15.00'),
                self::lineAdded('charge', '50.00', '50.00'),
            )
            ->when(static fn(Order $order) => $order->place(Instant::of(1000)))
            ->then(self::placed('35.00'))
            ->andState(static function (Order $order): void {
                self::assertSame(OrderState::Placed, $order->state());
                self::assertAmountDue($order, self::gbp('35.00'));
            });
    }

    #[Test]
    public function aRecurringInvoiceThatNetsNegativePlacesAtZeroAndRaisesTheExcessAsCredit(): void
    {
        // A downgrade credit larger than the cycle charge is an ordinary SaaS
        // event. Nobody can owe a negative amount, so the invoice places at zero and
        // the 10.00 excess becomes credit owed to the customer.
        self::scenario()
            ->given(
                self::drafted(OrderOrigin::RecurringInvoice),
                self::lineAdded('credit', '-60.00', '-60.00'),
                self::lineAdded('charge', '50.00', '50.00'),
            )
            ->when(static fn(Order $order) => $order->place(Instant::of(1000)))
            ->then(self::placed('0.00'), new OrderNettedToCredit(new OrderTotals(self::gbp('10.00'), [])))
            ->andState(static function (Order $order): void {
                self::assertSame(OrderState::Placed, $order->state());
                self::assertAmountDue($order, self::gbp('0.00'));
                self::assertTrue(self::gbp('10.00')->isEqualTo($order
                    ->netCredit()
                    ->expect('The invoice netted below zero.')->amountDue));
            });
    }

    #[Test]
    public function aCreditNoteThatIsEntirelyNegativePlacesAtZeroAndCreditsItsWholeValue(): void
    {
        self::scenario()
            ->given(self::drafted(OrderOrigin::CreditNote), self::lineAdded('return', '-25.00', '-25.00'))
            ->when(static fn(Order $order) => $order->place(Instant::of(1000)))
            ->then(self::placed('0.00'), new OrderNettedToCredit(new OrderTotals(self::gbp('25.00'), [])))
            ->andState(static fn(Order $order) => self::assertTrue(self::gbp('25.00')->isEqualTo($order
                ->netCredit()
                ->expect('The credit note netted below zero.')->amountDue)));
    }

    #[Test]
    public function aTaxedCreditNoteCarriesItsTaxOnTheCreditRatherThanDroppingIt(): void
    {
        // The zero placement keeps no codes: an obligation of zero carrying tax
        // would post revenue for a document that reduced it. So the whole per-code
        // tax travels on the credit, as relief the consumer must post.
        self::scenario()
            ->given(
                self::drafted(OrderOrigin::CreditNote),
                self::taxedLineAdded('return', '-120.00', 'VAT_STD', '-20.00'),
            )
            ->when(static fn(Order $order) => $order->place(Instant::of(1000)))
            ->then(self::placed('0.00'), new OrderNettedToCredit(new OrderTotals(self::gbp('120.00'), [
                new TaxTotal('VAT_STD', self::gbp('20.00')),
            ])))
            ->andState(static function (Order $order): void {
                $credit = $order->netCredit()->expect('The credit note netted below zero.');

                self::assertTrue(self::gbp('100.00')->isEqualTo($credit->netOfTax()));
                self::assertSame('VAT_STD', $credit->taxes[0]->code);
            });
    }

    #[Test]
    public function aCreditThatWouldRelieveMoreTaxThanItIsWorthPlacesWithTheReliefOnThePlacement(): void
    {
        // An exempt 110.00 charge against a standard-rated 120.00 credit carrying
        // 20.00 of VAT. The customer is owed 10.00, and 20.00 of VAT is relieved: a
        // credit carrying the code would have a net of -10.00, so the zero placement
        // keeps it (and its entry posts the relief) and the credit is untaxed.
        self::scenario()
            ->given(
                self::drafted(OrderOrigin::Adjustment),
                self::lineAdded('charge', '110.00'),
                self::taxedLineAdded('credit', '-120.00', 'VAT_STD', '-20.00'),
            )
            ->when(static fn(Order $order) => $order->place(Instant::of(1000)))
            ->then(new OrderPlaced(new OrderTotals(self::gbp('0.00'), [new TaxTotal(
                'VAT_STD',
                self::gbp('-20.00'),
            )]), Instant::of(1000)), new OrderNettedToCredit(new OrderTotals(self::gbp('10.00'), [])))
            ->andState(static function (Order $order): void {
                self::assertSame(OrderState::Placed, $order->state());
                self::assertAmountDue($order, self::gbp('0.00'));
                self::assertSame([], $order->netCredit()->expect('The adjustment netted below zero.')->taxes);
            });
    }

    #[Test]
    public function aZeroObligationCanBeMarkedPaidWithAZeroAllocation(): void
    {
        // Nothing ever allocates to a zero obligation, so a consumer that wants such an
        // order paid rather than placed marks it with nothing (docs/integration.md).
        self::scenario()
            ->given(
                self::drafted(OrderOrigin::CreditNote),
                self::lineAdded('return', '-25.00', '-25.00'),
                self::placed('0.00'),
                new OrderNettedToCredit(new OrderTotals(self::gbp('25.00'), [])),
            )
            ->when(static fn(Order $order) => $order->markPaid(self::gbp('0.00')))
            ->then(new OrderMarkedPaid(self::gbp('0.00')))
            ->andState(static fn(Order $order) => self::assertSame(OrderState::Paid, $order->state()));
    }

    #[Test]
    public function anInvoiceThatNetsToExactlyZeroPlacesWithoutRaisingCredit(): void
    {
        self::scenario()
            ->given(
                self::drafted(OrderOrigin::RecurringInvoice),
                self::lineAdded('credit', '-50.00', '-50.00'),
                self::lineAdded('charge', '50.00', '50.00'),
            )
            ->when(static fn(Order $order) => $order->place(Instant::of(1000)))
            ->then(self::placed('0.00'))
            ->andState(static fn(Order $order) => self::assertTrue($order->netCredit()->isNone()));
    }

    #[Test]
    public function aRenewalWhoseDiscountExceedsItsChargeIsRefused(): void
    {
        // A recurring invoice is corrective, so only the discount guard stops the excess
        // becoming customer credit.
        self::scenario()
            ->given(
                self::drafted(OrderOrigin::RecurringInvoice),
                self::lineAdded('starter', '8.50', '8.50'),
                new OrderDiscountApplied(self::orderDiscount('10.00')),
            )
            ->when(static fn(Order $order) => $order->place(Instant::of(1000)))
            ->thenFailsWith(DomainException::class, 'never customer credit');
    }

    #[Test]
    public function aCheckoutWhoseDiscountExceedsItsBasketIsStillRejectedAtPlacement(): void
    {
        // No prior commitment to credit against, so this is a pricing bug, not a credit.
        self::scenario()
            ->given(
                self::drafted(OrderOrigin::Checkout),
                self::lineAdded('line-1', '5.00', '5.00'),
                new OrderDiscountApplied(self::orderDiscount('20.00')),
            )
            ->when(static fn(Order $order) => $order->place(Instant::of(1000)))
            ->thenFailsWith(DomainException::class, 'never customer credit')
            // Refusing placement leaves the order drafted with no frozen price.
            ->andState(static function (Order $order): void {
                self::assertSame(OrderState::Drafted, $order->state());
                self::assertTrue($order->amountDue()->isNone());
                self::assertTrue($order->netCredit()->isNone());
            });
    }

    #[Test]
    public function placingAnOrderWithNoLinesIsRejected(): void
    {
        self::scenario()
            ->given(self::drafted())
            ->when(static fn(Order $order) => $order->place(Instant::of(1000)))
            ->thenFailsWith(DomainException::class, 'An order must have at least one line before it can be placed.')
            ->andState(static function (Order $order): void {
                self::assertSame(OrderState::Drafted, $order->state());
                self::assertTrue($order->amountDue()->isNone());
            });
    }

    #[Test]
    public function aPaidOrderCannotBePlacedAgain(): void
    {
        // The reversal edge (`Paid -> Placed`, for `markUnpaid`) must not double as a
        // placement edge: otherwise a retried or redelivered `PlaceOrder` would silently
        // un-pay a funded order, recording a second `billing.order.placed` with no
        // `billing.order.marked_unpaid` explaining it.
        self::scenario()
            ->given(...self::paidFacts())
            ->when(static fn(Order $order) => $order->place(Instant::of(2000)))
            ->thenFailsWith(DomainException::class, 'Cannot place an order in the paid state.')
            ->andState(static function (Order $order): void {
                self::assertSame(OrderState::Paid, $order->state());
                self::assertAmountDue($order, self::gbp('42.00'));
            });
    }

    #[Test]
    public function aPartiallyPaidOrderCannotBePlacedAgain(): void
    {
        self::scenario()
            ->given(...self::placedFacts())
            ->given(new OrderMarkedPartiallyPaid(self::gbp('20.00')))
            ->when(static fn(Order $order) => $order->place(Instant::of(2000)))
            ->thenFailsWith(DomainException::class, 'Cannot place an order in the partially_paid state.')
            ->andState(static function (Order $order): void {
                self::assertSame(OrderState::PartiallyPaid, $order->state());
                self::assertAmountDue($order, self::gbp('42.00'));
            });
    }

    #[Test]
    public function anOrderCannotBePlacedTwice(): void
    {
        self::scenario()
            ->given(...self::placedFacts())
            ->when(static fn(Order $order) => $order->place(Instant::of(2000)))
            ->thenFailsWith(DomainException::class, 'Cannot place an order in the placed state.')
            // The second placement neither re-priced the order nor moved its state.
            ->andState(static function (Order $order): void {
                self::assertSame(OrderState::Placed, $order->state());
                self::assertAmountDue($order, self::gbp('42.00'));
            });
    }

    // --- Deadlines and expiry ---------------------------------------------

    #[Test]
    public function aPaymentDeadlineCanBeSetOnlyAfterPlacement(): void
    {
        self::scenario()
            ->given(self::drafted())
            ->when(static fn(Order $order) => $order->setPaymentDeadline(
                DeadlineId::fromString('dl-1'),
                Instant::of(9999),
            ))
            ->thenFailsWith(
                DomainException::class,
                'A payment deadline can only be set on a placed or partially paid order.',
            )
            ->andState(static fn(Order $order) => self::assertTrue($order->paymentDeadlineId()->isNone()));
    }

    #[Test]
    public function aPaymentDeadlineCanBeResetOnAPartiallyPaidOrder(): void
    {
        self::scenario()
            ->given(...self::placedFacts())
            ->given(
                new OrderPaymentDeadlineSet(DeadlineId::fromString('dl-1'), Instant::of(5000)),
                new OrderMarkedPartiallyPaid(self::gbp('20.00')),
            )
            ->when(static fn(Order $order) => $order->setPaymentDeadline(
                DeadlineId::fromString('dl-reset'),
                Instant::of(9999),
            ))
            ->then(new OrderPaymentDeadlineSet(DeadlineId::fromString('dl-reset'), Instant::of(9999)))
            // The reset replaces the deadline rather than accumulating a second one.
            ->andState(static function (Order $order): void {
                self::assertTrue($order->paymentDeadlineId()->isSome());
                self::assertTrue(
                    $order
                        ->paymentDeadlineId()
                        ->expect('a deadline was set')
                        ->equals(DeadlineId::fromString('dl-reset')),
                );
                self::assertTrue(
                    $order->paymentDeadlineAt()->expect('a deadline was set')->isEqualTo(Instant::of(9999)),
                );
            });
    }

    #[Test]
    public function aPlacedOrderExpiresWhenTheDeadlinePasses(): void
    {
        self::scenario()
            ->given(...self::placedFacts())
            ->given(new OrderPaymentDeadlineSet(DeadlineId::fromString('dl-1'), Instant::of(9999)))
            ->when(static fn(Order $order) => $order->expire(Instant::of(10_000)))
            ->then(new OrderExpired(Instant::of(10_000)))
            ->andState(static fn(Order $order) => self::assertSame(OrderState::Expired, $order->state()));
    }

    #[Test]
    public function aPartiallyPaidOrderExpiresWhenTheFallbackNeverPays(): void
    {
        self::scenario()
            ->given(...self::placedFacts())
            ->given(
                new OrderMarkedPartiallyPaid(self::gbp('20.00')),
                new OrderPaymentDeadlineSet(DeadlineId::fromString('dl-reset'), Instant::of(9999)),
            )
            ->when(static fn(Order $order) => $order->expire(Instant::of(10_000)))
            ->then(new OrderExpired(Instant::of(10_000)))
            ->andState(static fn(Order $order) => self::assertSame(OrderState::Expired, $order->state()));
    }

    #[Test]
    public function anOrderWhoseSettlementIsSuspendedCannotExpire(): void
    {
        self::scenario()
            ->given(...self::placedFacts())
            ->given(new OrderPaymentDeadlineSet(DeadlineId::fromString('dl-1'), Instant::of(9999)))
            ->given(new OrderSettlementSuspended())
            ->when(static fn(Order $order) => $order->expire(Instant::of(10_000)))
            ->thenFailsWith(DomainException::class, 'cannot expire while its settlement is suspended')
            ->andState(static fn(Order $order) => self::assertSame(OrderState::Placed, $order->state()));
    }

    #[Test]
    public function aResumedOrderExpiresAgain(): void
    {
        self::scenario()
            ->given(...self::placedFacts())
            ->given(new OrderSettlementSuspended(), new OrderSettlementResumed())
            ->when(static fn(Order $order) => $order->expire(Instant::of(10_000)))
            ->then(new OrderExpired(Instant::of(10_000)));
    }

    #[Test]
    public function aDraftedOrderCannotExpire(): void
    {
        self::scenario()
            ->given(self::drafted())
            ->when(static fn(Order $order) => $order->expire(Instant::of(10_000)))
            ->thenFailsWith(DomainException::class, 'Cannot expire an order in the drafted state.')
            ->andState(static fn(Order $order) => self::assertSame(OrderState::Drafted, $order->state()));
    }

    // --- Settlement suspension --------------------------------------------

    #[Test]
    public function settlementCanBeSuspendedOnAPlacedOrder(): void
    {
        self::scenario()
            ->given(...self::placedFacts())
            ->when(static fn(Order $order) => $order->suspendSettlement())
            ->then(new OrderSettlementSuspended())
            ->andState(static fn(Order $order) => self::assertTrue($order->isSettlementSuspended()));
    }

    #[Test]
    public function aSuspendedSettlementCanBeResumed(): void
    {
        self::scenario()
            ->given(...self::placedFacts())
            ->given(new OrderSettlementSuspended())
            ->when(static fn(Order $order) => $order->resumeSettlement())
            ->then(new OrderSettlementResumed())
            ->andState(static fn(Order $order) => self::assertFalse($order->isSettlementSuspended()));
    }

    #[Test]
    public function aTerminatedOrderCannotHaveItsSettlementResumed(): void
    {
        // Nothing clears the hold on a terminal transition, so the flag survives cancellation. Before
        // the liveness guard this recorded billing.order.settlement_resumed onto the permanent history of a
        // cancelled order — and only then threw, on the deadline that follows it in the same batch.
        self::scenario()
            ->given(...self::placedFacts())
            ->given(new OrderSettlementSuspended())
            ->given(new OrderCancelled())
            ->when(static fn(Order $order) => $order->resumeSettlement())
            ->thenFailsWith(DomainException::class, 'Settlement can only be resumed on a live')
            ->andState(static fn(Order $order) => self::assertFalse(
                $order->isSettlementSuspended(),
                'A hold settlement can no longer act on must not still read as held.',
            ));
    }

    #[Test]
    public function settlementCannotBeSuspendedTwice(): void
    {
        self::scenario()
            ->given(...self::placedFacts())
            ->given(new OrderSettlementSuspended())
            ->when(static fn(Order $order) => $order->suspendSettlement())
            ->thenFailsWith(DomainException::class, 'Settlement is already suspended for this order.')
            ->andState(static fn(Order $order) => self::assertTrue($order->isSettlementSuspended()));
    }

    #[Test]
    public function settlementCannotBeResumedWhenNotSuspended(): void
    {
        self::scenario()
            ->given(...self::placedFacts())
            ->when(static fn(Order $order) => $order->resumeSettlement())
            ->thenFailsWith(DomainException::class, 'Settlement is not suspended for this order.')
            ->andState(static fn(Order $order) => self::assertFalse($order->isSettlementSuspended()));
    }

    #[Test]
    public function settlementCannotBeSuspendedBeforePlacement(): void
    {
        self::scenario()
            ->given(self::drafted())
            ->when(static fn(Order $order) => $order->suspendSettlement())
            ->thenFailsWith(
                DomainException::class,
                'Settlement can only be suspended on a live (placed or partially paid) order.',
            )
            ->andState(static fn(Order $order) => self::assertFalse($order->isSettlementSuspended()));
    }

    // --- Cancellation -----------------------------------------------------

    #[Test]
    public function aDraftedOrderCanBeCancelled(): void
    {
        self::scenario()
            ->given(self::drafted())
            ->when(static fn(Order $order) => $order->cancel())
            ->then(new OrderCancelled())
            ->andState(static fn(Order $order) => self::assertSame(OrderState::Cancelled, $order->state()));
    }

    #[Test]
    public function aPlacedOrderCanBeCancelled(): void
    {
        self::scenario()
            ->given(...self::placedFacts())
            ->when(static fn(Order $order) => $order->cancel())
            ->then(new OrderCancelled())
            ->andState(static fn(Order $order) => self::assertSame(OrderState::Cancelled, $order->state()));
    }

    // --- Allocation -------------------------------------------------------

    #[Test]
    public function aPartialAllocationMovesAPlacedOrderToPartiallyPaid(): void
    {
        self::scenario()
            ->given(...self::placedFacts())
            ->when(static fn(Order $order) => $order->markPartiallyPaid(self::gbp('20.00')))
            ->then(new OrderMarkedPartiallyPaid(self::gbp('20.00')))
            ->andState(static fn(Order $order) => self::assertSame(OrderState::PartiallyPaid, $order->state()));
    }

    #[Test]
    public function aFurtherPartialAllocationLeavesTheOrderPartiallyPaid(): void
    {
        self::scenario()
            ->given(...self::placedFacts())
            ->given(new OrderMarkedPartiallyPaid(self::gbp('20.00')))
            ->when(static fn(Order $order) => $order->markPartiallyPaid(self::gbp('30.00')))
            ->then(new OrderMarkedPartiallyPaid(self::gbp('30.00')))
            ->andState(static fn(Order $order) => self::assertSame(OrderState::PartiallyPaid, $order->state()));
    }

    #[Test]
    public function fullPaymentDrivesAPartiallyPaidOrderToPaid(): void
    {
        self::scenario()
            ->given(...self::placedFacts())
            ->given(new OrderMarkedPartiallyPaid(self::gbp('20.00')), new OrderMarkedPartiallyPaid(self::gbp('30.00')))
            ->when(static fn(Order $order) => $order->markPaid(self::gbp('42.00')))
            ->then(new OrderMarkedPaid(self::gbp('42.00')))
            ->andState(static fn(Order $order) => self::assertSame(OrderState::Paid, $order->state()));
    }

    #[Test]
    public function aDraftedOrderCannotBeMarkedPaid(): void
    {
        self::scenario()
            ->given(self::drafted())
            ->when(static fn(Order $order) => $order->markPaid(self::gbp('42.00')))
            ->thenFailsWith(DomainException::class, 'Cannot mark paid an order in the drafted state.')
            ->andState(static fn(Order $order) => self::assertSame(OrderState::Drafted, $order->state()));
    }

    #[Test]
    public function anAllocationInADifferentCurrencyIsRejected(): void
    {
        self::scenario()
            ->given(...self::placedFacts())
            ->when(static fn(Order $order) => $order->markPaid(Money::of('42.00', 'USD')))
            ->thenFailsWith(DomainException::class, 'The allocation currency must match the order currency GBP.')
            ->andState(static fn(Order $order) => self::assertSame(OrderState::Placed, $order->state()));
    }

    #[Test]
    public function markingPaidWithATotalBelowTheAmountDueIsRejected(): void
    {
        self::scenario()
            ->given(...self::placedFacts())
            ->when(static fn(Order $order) => $order->markPaid(self::gbp('1.00')))
            ->thenFailsWith(
                DomainException::class,
                'Marking an order paid requires the allocation to equal the amount due exactly.',
            )
            ->andState(static fn(Order $order) => self::assertSame(OrderState::Placed, $order->state()));
    }

    #[Test]
    public function markingPaidWithATotalAboveTheAmountDueIsRejected(): void
    {
        self::scenario()
            ->given(...self::placedFacts())
            ->when(static fn(Order $order) => $order->markPaid(self::gbp('50.00')))
            ->thenFailsWith(
                DomainException::class,
                'Marking an order paid requires the allocation to equal the amount due exactly.',
            )
            ->andState(static fn(Order $order) => self::assertSame(OrderState::Placed, $order->state()));
    }

    #[Test]
    public function markingPartiallyPaidWithANegativeAmountIsRejected(): void
    {
        self::scenario()
            ->given(...self::placedFacts())
            ->when(static fn(Order $order) => $order->markPartiallyPaid(self::gbp('-1.00')))
            ->thenFailsWith(
                DomainException::class,
                'A partial allocation must be greater than zero and less than the amount due.',
            )
            ->andState(static fn(Order $order) => self::assertSame(OrderState::Placed, $order->state()));
    }

    #[Test]
    public function markingPartiallyPaidWithTheFullAmountDueIsRejected(): void
    {
        self::scenario()
            ->given(...self::placedFacts())
            ->when(static fn(Order $order) => $order->markPartiallyPaid(self::gbp('42.00')))
            ->thenFailsWith(
                DomainException::class,
                'A partial allocation must be greater than zero and less than the amount due.',
            )
            ->andState(static fn(Order $order) => self::assertSame(OrderState::Placed, $order->state()));
    }

    #[Test]
    public function markingPartiallyPaidAboveTheAmountDueIsRejected(): void
    {
        self::scenario()
            ->given(...self::placedFacts())
            ->when(static fn(Order $order) => $order->markPartiallyPaid(self::gbp('50.00')))
            ->thenFailsWith(
                DomainException::class,
                'A partial allocation must be greater than zero and less than the amount due.',
            )
            ->andState(static fn(Order $order) => self::assertSame(OrderState::Placed, $order->state()));
    }

    #[Test]
    public function aPaidOrderCanBeReversedToPartiallyPaid(): void
    {
        // A chargeback reverses the allocation, and paid-state derives from what is
        // allocated — so the order falls back rather than staying paid.
        self::scenario()
            ->given(...self::paidFacts())
            ->when(static fn(Order $order) => $order->markPartiallyPaid(self::gbp('20.00')))
            ->then(new OrderMarkedPartiallyPaid(self::gbp('20.00')))
            ->andState(static fn(Order $order) => self::assertSame(OrderState::PartiallyPaid, $order->state()));
    }

    #[Test]
    public function markingPartiallyPaidWithZeroIsRejected(): void
    {
        // Nothing allocated is not a partial allocation. The zero case has its
        // own command, so `partially_paid` never lies about a fully reversed order.
        self::scenario()
            ->given(...self::paidFacts())
            ->when(static fn(Order $order) => $order->markPartiallyPaid(self::gbp('0.00')))
            ->thenFailsWith(
                DomainException::class,
                'A partial allocation must be greater than zero and less than the amount due.',
            )
            ->andState(static fn(Order $order) => self::assertSame(OrderState::Paid, $order->state()));
    }

    #[Test]
    public function aPaidOrderFullyReversedFallsBackToPlaced(): void
    {
        self::scenario()
            ->given(...self::paidFacts())
            ->when(static fn(Order $order) => $order->markUnpaid())
            ->then(new OrderMarkedUnpaid())
            ->andState(static function (Order $order): void {
                self::assertSame(OrderState::Placed, $order->state());
                // The frozen price survives the reversal — the obligation is unchanged.
                self::assertAmountDue($order, self::gbp('42.00'));
            });
    }

    #[Test]
    public function aPartiallyPaidOrderFullyReversedFallsBackToPlaced(): void
    {
        self::scenario()
            ->given(...self::placedFacts())
            ->given(new OrderMarkedPartiallyPaid(self::gbp('20.00')))
            ->when(static fn(Order $order) => $order->markUnpaid())
            ->then(new OrderMarkedUnpaid())
            ->andState(static fn(Order $order) => self::assertSame(OrderState::Placed, $order->state()));
    }

    #[Test]
    public function anOrderWithNothingAllocatedCannotBeMarkedUnpaid(): void
    {
        self::scenario()
            ->given(...self::placedFacts())
            ->when(static fn(Order $order) => $order->markUnpaid())
            ->thenFailsWith(DomainException::class, 'Cannot mark unpaid an order in the placed state.')
            ->andState(static fn(Order $order) => self::assertSame(OrderState::Placed, $order->state()));
    }

    #[Test]
    public function aFullyReversedOrderCanBeCollectedAgain(): void
    {
        // Falling back to Placed is not a dead end: the order is live and collectable.
        self::scenario()
            ->given(...self::paidFacts())
            ->given(new OrderMarkedUnpaid())
            ->when(static fn(Order $order) => $order->markPaid(self::gbp('42.00')))
            ->then(new OrderMarkedPaid(self::gbp('42.00')))
            ->andState(static fn(Order $order) => self::assertSame(OrderState::Paid, $order->state()));
    }

    // --- Refunds ----------------------------------------------------------

    #[Test]
    public function aPaidOrderCanBeFullyRefunded(): void
    {
        self::scenario()
            ->given(...self::paidFacts())
            ->when(static fn(Order $order) => $order->markRefunded(self::gbp('42.00')))
            ->then(new OrderMarkedRefunded(self::gbp('42.00')))
            ->andState(static fn(Order $order) => self::assertSame(OrderState::Refunded, $order->state()));
    }

    #[Test]
    public function aPaidOrderCanBePartiallyRefunded(): void
    {
        self::scenario()
            ->given(...self::paidFacts())
            ->when(static fn(Order $order) => $order->markPartiallyRefunded(self::gbp('10.00')))
            ->then(new OrderMarkedPartiallyRefunded(self::gbp('10.00')))
            ->andState(static fn(Order $order) => self::assertSame(OrderState::PartiallyRefunded, $order->state()));
    }

    #[Test]
    public function aPartiallyRefundedOrderCanThenBeFullyRefunded(): void
    {
        self::scenario()
            ->given(...self::paidFacts())
            ->given(new OrderMarkedPartiallyRefunded(self::gbp('10.00')))
            ->when(static fn(Order $order) => $order->markRefunded(self::gbp('42.00')))
            ->then(new OrderMarkedRefunded(self::gbp('42.00')))
            ->andState(static fn(Order $order) => self::assertSame(OrderState::Refunded, $order->state()));
    }

    #[Test]
    public function aPlacedOrderCannotBeRefunded(): void
    {
        self::scenario()
            ->given(...self::placedFacts())
            ->when(static fn(Order $order) => $order->markRefunded(self::gbp('42.00')))
            ->thenFailsWith(DomainException::class, 'Cannot mark refunded an order in the placed state.')
            ->andState(static fn(Order $order) => self::assertSame(OrderState::Placed, $order->state()));
    }

    #[Test]
    public function markingRefundedWithATotalBelowThePaidTotalIsRejected(): void
    {
        self::scenario()
            ->given(...self::paidFacts())
            ->when(static fn(Order $order) => $order->markRefunded(self::gbp('1.00')))
            ->thenFailsWith(
                DomainException::class,
                'Marking an order refunded requires the refund to equal the paid total exactly.',
            )
            ->andState(static fn(Order $order) => self::assertSame(OrderState::Paid, $order->state()));
    }

    #[Test]
    public function markingRefundedWithATotalAboveThePaidTotalIsRejected(): void
    {
        self::scenario()
            ->given(...self::paidFacts())
            ->when(static fn(Order $order) => $order->markRefunded(self::gbp('50.00')))
            ->thenFailsWith(
                DomainException::class,
                'Marking an order refunded requires the refund to equal the paid total exactly.',
            )
            ->andState(static fn(Order $order) => self::assertSame(OrderState::Paid, $order->state()));
    }

    #[Test]
    public function markingPartiallyRefundedWithZeroIsRejected(): void
    {
        self::scenario()
            ->given(...self::paidFacts())
            ->when(static fn(Order $order) => $order->markPartiallyRefunded(self::gbp('0.00')))
            ->thenFailsWith(
                DomainException::class,
                'A partial refund must be greater than zero and less than the paid total.',
            )
            ->andState(static fn(Order $order) => self::assertSame(OrderState::Paid, $order->state()));
    }

    #[Test]
    public function markingPartiallyRefundedWithTheFullPaidTotalIsRejected(): void
    {
        self::scenario()
            ->given(...self::paidFacts())
            ->when(static fn(Order $order) => $order->markPartiallyRefunded(self::gbp('42.00')))
            ->thenFailsWith(
                DomainException::class,
                'A partial refund must be greater than zero and less than the paid total.',
            )
            ->andState(static fn(Order $order) => self::assertSame(OrderState::Paid, $order->state()));
    }

    #[Test]
    public function markingPartiallyRefundedAboveThePaidTotalIsRejected(): void
    {
        self::scenario()
            ->given(...self::paidFacts())
            ->when(static fn(Order $order) => $order->markPartiallyRefunded(self::gbp('50.00')))
            ->thenFailsWith(
                DomainException::class,
                'A partial refund must be greater than zero and less than the paid total.',
            )
            ->andState(static fn(Order $order) => self::assertSame(OrderState::Paid, $order->state()));
    }

    #[Test]
    public function aPartiallyRefundedOrderTakesASecondPartialRefund(): void
    {
        self::scenario()
            ->given(...self::paidFacts())
            ->given(new OrderMarkedPartiallyRefunded(self::gbp('10.00')))
            ->when(static fn(Order $order) => $order->markPartiallyRefunded(self::gbp('25.00')))
            ->then(new OrderMarkedPartiallyRefunded(self::gbp('25.00')))
            ->andState(static fn(Order $order) => self::assertSame(OrderState::PartiallyRefunded, $order->state()));
    }

    #[Test]
    public function aSecondPartialRefundThatDoesNotGrowTheTotalIsRefused(): void
    {
        self::scenario()
            ->given(...self::paidFacts())
            ->given(new OrderMarkedPartiallyRefunded(self::gbp('10.00')))
            ->when(static fn(Order $order) => $order->markPartiallyRefunded(self::gbp('10.00')))
            ->thenFailsWith(DomainException::class, 'A refunded total only grows: 10.00 is not more than the 10.00');
    }

    #[Test]
    public function aCompletedOrderCanBePartiallyThenFullyRefunded(): void
    {
        self::scenario()
            ->given(...self::paidFacts())
            ->given(new OrderCompleted(), new OrderMarkedPartiallyRefunded(self::gbp('10.00')))
            ->when(static fn(Order $order) => $order->markRefunded(self::gbp('42.00')))
            ->then(new OrderMarkedRefunded(self::gbp('42.00')))
            ->andState(static fn(Order $order) => self::assertSame(OrderState::Refunded, $order->state()));
    }

    #[Test]
    public function aCompletedOrderCanBeFullyRefunded(): void
    {
        self::scenario()
            ->given(...self::paidFacts())
            ->given(new OrderCompleted())
            ->when(static fn(Order $order) => $order->markRefunded(self::gbp('42.00')))
            ->then(new OrderMarkedRefunded(self::gbp('42.00')));
    }

    #[Test]
    public function aChargebackAfterAPartialRefundLeavesTheOrderPartiallyPaid(): void
    {
        self::scenario()
            ->given(...self::paidFacts())
            ->given(new OrderMarkedPartiallyRefunded(self::gbp('10.00')))
            ->when(static fn(Order $order) => $order->markPartiallyPaid(self::gbp('20.00')))
            ->then(new OrderMarkedPartiallyPaid(self::gbp('20.00')))
            ->andState(static fn(Order $order) => self::assertSame(OrderState::PartiallyPaid, $order->state()));
    }

    #[Test]
    public function aChargebackOfEverythingAPartiallyRefundedOrderHoldsLeavesItUnpaid(): void
    {
        self::scenario()
            ->given(...self::paidFacts())
            ->given(new OrderMarkedPartiallyRefunded(self::gbp('10.00')))
            ->when(static fn(Order $order) => $order->markUnpaid())
            ->then(new OrderMarkedUnpaid())
            ->andState(static fn(Order $order) => self::assertSame(OrderState::Placed, $order->state()));
    }

    #[Test]
    public function aPartiallyPaidOrderIsNotPartiallyRefunded(): void
    {
        self::scenario()
            ->given(...self::placedFacts())
            ->given(new OrderMarkedPartiallyPaid(self::gbp('20.00')))
            ->when(static fn(Order $order) => $order->markPartiallyRefunded(self::gbp('5.00')))
            ->thenFailsWith(
                DomainException::class,
                'Cannot mark partially refunded an order in the partially_paid state.',
            );
    }

    #[Test]
    public function anOrderRefundedThenFundedAgainCanStillBeFullyRefunded(): void
    {
        // 42 paid, 10 refunded (32 held), a chargeback leaves 20, the customer pays 22 more
        // (42 held). Refunding the 42 now held makes the running refunded total 52.
        self::scenario()
            ->given(...self::paidFacts())
            ->given(
                new OrderMarkedPartiallyRefunded(self::gbp('10.00')),
                new OrderMarkedPartiallyPaid(self::gbp('20.00')),
                new OrderMarkedPaid(self::gbp('42.00')),
            )
            ->when(static fn(Order $order) => $order->markRefunded(self::gbp('52.00')))
            ->then(new OrderMarkedRefunded(self::gbp('52.00')))
            ->andState(static function (Order $order): void {
                self::assertTrue($order->funded()->expect('the order was funded')->isEqualTo(self::gbp('52.00')));
                self::assertTrue($order->refunded()->expect('the order was refunded')->isEqualTo(self::gbp('52.00')));
            });
    }

    #[Test]
    public function anOrderRefundedThenFundedAgainCanBePartiallyRefundedPastItsAmountDue(): void
    {
        // The same history; refunding 35 of the 42 now held makes the running total 45.
        self::scenario()
            ->given(...self::paidFacts())
            ->given(
                new OrderMarkedPartiallyRefunded(self::gbp('10.00')),
                new OrderMarkedPartiallyPaid(self::gbp('20.00')),
                new OrderMarkedPaid(self::gbp('42.00')),
            )
            ->when(static fn(Order $order) => $order->markPartiallyRefunded(self::gbp('45.00')))
            ->then(new OrderMarkedPartiallyRefunded(self::gbp('45.00')));
    }

    #[Test]
    public function anOrderWhoseRefundIsReversedCanBeRefundedAgain(): void
    {
        // 42 paid and refunded; the provider reverses the refund, so the 42 is allocated again.
        self::scenario()
            ->given(...self::paidFacts())
            ->given(new OrderMarkedRefunded(self::gbp('42.00')), new OrderMarkedPaid(self::gbp('42.00')))
            ->when(static fn(Order $order) => $order->markRefunded(self::gbp('42.00')))
            ->then(new OrderMarkedRefunded(self::gbp('42.00')))
            ->andState(static function (Order $order): void {
                self::assertTrue($order->funded()->expect('the order was funded')->isEqualTo(self::gbp('42.00')));
                self::assertTrue($order->refunded()->expect('the order was refunded')->isEqualTo(self::gbp('42.00')));
            });
    }

    #[Test]
    public function aReversedRefundLeavesTheRefundsThatStand(): void
    {
        // 42 paid, 10 and then 30 refunded (2 held); the 30 is reversed, so 32 is held and 10 stays refunded.
        self::scenario()
            ->given(...self::paidFacts())
            ->given(
                new OrderMarkedPartiallyRefunded(self::gbp('10.00')),
                new OrderMarkedRefunded(self::gbp('40.00')),
                new OrderMarkedPartiallyPaid(self::gbp('32.00')),
            )
            ->thenState(static function (Order $order): void {
                self::assertTrue($order->funded()->expect('the order was funded')->isEqualTo(self::gbp('42.00')));
                self::assertTrue($order->refunded()->expect('the order was refunded')->isEqualTo(self::gbp('10.00')));
            });
    }

    #[Test]
    public function anOrderReportsWhatItWasFundedAndWhatItHasRefunded(): void
    {
        self::scenario()
            ->given(...self::placedFacts())
            ->thenState(static function (Order $order): void {
                self::assertTrue($order->funded()->isNone());
                self::assertTrue($order->refunded()->isNone());
            });

        self::scenario()
            ->given(...self::paidFacts())
            ->given(new OrderMarkedPartiallyRefunded(self::gbp('10.00')))
            ->thenState(static function (Order $order): void {
                self::assertTrue($order->funded()->expect('the order was funded')->isEqualTo(self::gbp('42.00')));
                self::assertTrue($order->refunded()->expect('the order was refunded')->isEqualTo(self::gbp('10.00')));
            });
    }

    // --- Completion -------------------------------------------------------

    #[Test]
    public function aPaidOrderCanBeCompleted(): void
    {
        self::scenario()
            ->given(...self::paidFacts())
            ->when(static fn(Order $order) => $order->complete())
            ->then(new OrderCompleted())
            ->andState(static fn(Order $order) => self::assertSame(OrderState::Completed, $order->state()));
    }

    #[Test]
    public function aPlacedOrderCannotBeCompleted(): void
    {
        self::scenario()
            ->given(...self::placedFacts())
            ->when(static fn(Order $order) => $order->complete())
            ->thenFailsWith(DomainException::class, 'Cannot complete an order in the placed state.')
            ->andState(static fn(Order $order) => self::assertSame(OrderState::Placed, $order->state()));
    }

    // --- Persistence ------------------------------------------------------

    #[Test]
    public function itReconstitutesItsFullStateFromTheEventStream(): void
    {
        // A repository round-trip: the scenario DSL never touches a message store, so
        // this stays in the direct style.
        $id = OrderId::fromString('order-42');

        /** @var EventSourcedAggregateRootRepository<Order> $repository */
        $repository = new EventSourcedAggregateRootRepository(Order::class, new InMemoryMessageRepository());

        $order = Order::draft(
            new DraftOrder($id, CustomerId::fromString('cust-1'), OrderOrigin::Checkout, Currency::of('GBP')),
        );
        $order->addLine(self::line('line-1', '42.00', '42.00'));
        $order->place(Instant::of(1000));
        $order->markPaid(self::gbp('42.00'));
        $repository->persist($order);

        $retrieved = $repository->retrieve($id);

        self::assertSame(OrderState::Paid, $retrieved->state());
        self::assertAmountDue($retrieved, self::gbp('42.00'));
        self::assertSame(4, $retrieved->aggregateRootVersion());
    }

    private static function draftedOrder(OrderOrigin $origin = OrderOrigin::Checkout, string $currency = 'GBP'): Order
    {
        return Order::draft(
            new DraftOrder(
                OrderId::fromString('order-1'),
                CustomerId::fromString('cust-1'),
                $origin,
                Currency::of($currency),
            ),
        );
    }
}
