<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Process;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\Financing\EndingReason;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Process\EventId;
use JoelButcher\Billing\Contracts\Process\LenderAdvanceState;
use JoelButcher\Billing\Contracts\Process\PendingMovement;
use JoelButcher\Billing\Contracts\Process\RefundCoordinationState;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/**
 * The memory a saga's state keeps across MORE than one fact.
 *
 * Dedupe records are histories, not last-seen markers, and a movement folded on one stream must
 * not cost the others theirs. A test that only ever folds one fact cannot tell either apart from
 * a state that remembers just the latest thing it saw — so these fold two, then go back to the
 * first.
 */
#[CoversClass(PendingMovement::class)]
#[CoversClass(LenderAdvanceState::class)]
#[CoversClass(RefundCoordinationState::class)]
final class SagaStateHistoryTest extends TestCase
{
    private static function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }

    private static function obligation(string $order = 'order-1'): ObligationRef
    {
        return ObligationRef::forOrder(OrderId::fromString($order));
    }

    private static function movement(string $expected = '120.00', string $order = 'order-1'): PendingMovement
    {
        return PendingMovement::of(OrderId::fromString($order), self::obligation($order), self::gbp($expected));
    }

    // ------------------------------------------------------- PendingMovement --

    #[Test]
    public function aRecordRedeliveredAfterALaterOneIsStillNotCountedTwice(): void
    {
        $movement = self::movement()
            ->record(EventId::fromString('evt-1'), self::obligation(), self::gbp('40.00'))
            ->record(EventId::fromString('evt-2'), self::obligation(), self::gbp('50.00'));

        $redelivered = $movement->record(EventId::fromString('evt-1'), self::obligation(), self::gbp('40.00'));

        self::assertTrue($redelivered->recorded->isEqualTo(self::gbp('90.00')));
        self::assertTrue($redelivered->hasAccountedFor(EventId::fromString('evt-1')));
        self::assertTrue($redelivered->hasAccountedFor(EventId::fromString('evt-2')));
    }

    #[Test]
    public function aSpillRedeliveredAfterALaterOneIsStillNotCountedTwice(): void
    {
        // 30 spilled, then 90 applied: redelivering the spill must not read as 150 of a 120 offer.
        $movement = self::movement()
            ->spill(EventId::fromString('evt-spill'), self::gbp('30.00'))
            ->record(EventId::fromString('evt-record'), self::obligation(), self::gbp('90.00'));

        $redelivered = $movement->spill(EventId::fromString('evt-spill'), self::gbp('30.00'));

        self::assertTrue($redelivered->excess->isEqualTo(self::gbp('30.00')));
        self::assertTrue($redelivered->isAccounted());
    }

    #[Test]
    public function aSpillRedeliveredAfterAnotherSpillIsStillNotCountedTwice(): void
    {
        $movement = self::movement()
            ->spill(EventId::fromString('evt-spill-1'), self::gbp('20.00'))
            ->spill(EventId::fromString('evt-spill-2'), self::gbp('10.00'));

        $redelivered = $movement->spill(EventId::fromString('evt-spill-1'), self::gbp('20.00'));

        self::assertTrue($redelivered->excess->isEqualTo(self::gbp('30.00')));
        self::assertTrue($redelivered->hasAccountedFor(EventId::fromString('evt-spill-1')));
    }

    // ----------------------------------------------------- LenderAdvanceState --

    #[Test]
    public function aPartlyExplainedOfferOnOneStreamLeavesTheOtherStreamsAwaited(): void
    {
        // An advance shared across two orders: one stream has applied part of its offer. Folding
        // that in must not forget that the other order's stream still owes an accounting — losing
        // it would resolve the distribution with that order's money unexplained.
        $state = LenderAdvanceState::fresh()
            ->moving(
                LenderAdvanceId::fromString('advance-1'),
                TransactionId::fromString('txn-advance-1'),
                [
                    'alloc-order-1' => self::movement('120.00', 'order-1'),
                    'alloc-order-2' => self::movement('80.00', 'order-2'),
                ],
                self::gbp('200.00'),
                self::gbp('200.00'),
                Instant::of(1_700_000_000),
            )
            ->account('alloc-order-1', static fn(PendingMovement $movement): PendingMovement => $movement->record(
                EventId::fromString('evt-record'),
                $movement->obligation,
                self::gbp('90.00'),
            ));

        self::assertTrue($state->awaiting('alloc-order-1')->isSome());
        self::assertTrue($state->awaiting('alloc-order-2')->isSome());
        self::assertFalse($state->isResolved());
    }

    #[Test]
    public function aReturnStateWithoutUndoneReadsAsNone(): void
    {
        // A state stored before an early ending could be planned has none of its fields. Built
        // from the nine arguments it always had, it must read as no early ending at all.
        $state = new LenderAdvanceState(None(), None(), [], [], None(), None(), None(), None(), None());

        self::assertTrue($state->undone->isNone());
        self::assertTrue($state->reason->isNone());
        self::assertTrue(LenderAdvanceState::fresh()->undone->isNone());
        self::assertTrue(LenderAdvanceState::fresh()->reason->isNone());
    }

    #[Test]
    public function anEarlyEndingsSplitSurvivesEveryStreamAccountingForItsMovement(): void
    {
        $state = LenderAdvanceState::fresh()
            ->moving(
                LenderAdvanceId::fromString('advance-1'),
                TransactionId::fromString('txn-end-rtl'),
                ['alloc-order-1' => self::movement('500.00', 'order-1')],
                self::gbp('500.00'),
                self::gbp('500.00'),
                Instant::of(1_700_000_000),
                undone: self::gbp('300.00'),
                reason: EndingReason::settledEarly(),
            )
            ->account('alloc-order-1', static fn(PendingMovement $movement): PendingMovement => $movement->record(
                EventId::fromString('evt-record'),
                $movement->obligation,
                self::gbp('500.00'),
            ));

        self::assertTrue($state->isResolved());
        self::assertTrue($state->undone->unwrapOr(null)?->isEqualTo(self::gbp('300.00')));
        self::assertTrue($state->reason->unwrapOr(null)?->equals(EndingReason::settledEarly()));
    }

    // ------------------------------------------------ RefundCoordinationState --

    #[Test]
    public function theProcessWideReversalRecordIsAHistoryNotTheLastFactSeen(): void
    {
        $state = RefundCoordinationState::fresh()
            ->accounted(EventId::fromString('evt-reversed-1'))
            ->accounted(EventId::fromString('evt-reversed-2'));

        self::assertTrue($state->hasAccountedFor(EventId::fromString('evt-reversed-1')));
        self::assertTrue($state->hasAccountedFor(EventId::fromString('evt-reversed-2')));
        self::assertFalse($state->hasAccountedFor(EventId::fromString('evt-reversed-3')));
    }

    #[Test]
    public function aCoordinationThatKnowsOnlyHalfOfItsIdentityHasNotStarted(): void
    {
        // Restored from a store, a state could name the payment without the order it funded (or the
        // reverse). Neither half alone can bound a reversal, so neither half alone starts anything.
        $paymentOnly = new RefundCoordinationState(Some(PaymentId::fromString('payment-1')), None(), []);
        $orderOnly = new RefundCoordinationState(None(), Some(OrderId::fromString('order-1')), []);

        self::assertFalse($paymentOnly->isStarted());
        self::assertFalse($orderOnly->isStarted());
        self::assertTrue(
            RefundCoordinationState::fresh()
                ->watching(PaymentId::fromString('payment-1'), OrderId::fromString('order-1'))
                ->isStarted(),
        );
    }
}
