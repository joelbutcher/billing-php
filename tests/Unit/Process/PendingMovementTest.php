<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Process;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Process\EventId;
use JoelButcher\Billing\Contracts\Process\PendingMovement;
use JoelButcher\Billing\Contracts\Process\ProcessStateKey;
use JoelButcher\Billing\Contracts\Process\ProcessType;
use JoelButcher\Billing\Contracts\Process\SavedProcess;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The bookkeeping that stops a saga finishing before its money has landed.
 *
 * "The stream replied" is not "the money went where it was aimed". Allocation caps what
 * it is offered and spills the rest, so a saga has to account for the whole offer —
 * applied plus spilled — before it may call a movement done. These tests pin that
 * arithmetic, including the partial case that is the entire point of it.
 */
#[CoversClass(PendingMovement::class)]
#[CoversClass(SavedProcess::class)]
final class PendingMovementTest extends TestCase
{
    private static function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }

    private static function order(string $id = 'order-1'): OrderId
    {
        return OrderId::fromString($id);
    }

    private static function obligation(string $id = 'order-1'): ObligationRef
    {
        return ObligationRef::forOrder(self::order($id));
    }

    private static function event(string $id = 'evt-1'): EventId
    {
        return EventId::fromString($id);
    }

    private static function movement(string $expected = '120.00', string $order = 'order-1'): PendingMovement
    {
        return PendingMovement::of(self::order($order), self::obligation($order), self::gbp($expected));
    }

    // ------------------------------------------------------- PendingMovement --

    #[Test]
    public function aFreshMovementHasBeenAccountedForByNothing(): void
    {
        $movement = self::movement();

        self::assertTrue($movement->order->equals(self::order()));
        self::assertTrue($movement->obligation->equals(self::obligation()));
        self::assertTrue($movement->expected->isEqualTo(self::gbp('120.00')));
        self::assertTrue($movement->recorded->isZero());
        self::assertTrue($movement->excess->isZero());
        self::assertTrue($movement->accounted()->isZero());
        self::assertFalse($movement->isAccounted());
    }

    #[Test]
    public function whatAllocationAppliedAndWhatItSpilledAreTrackedApart(): void
    {
        // Kept apart on purpose: a positive spill on a distribution means the advance did
        // NOT all land on an order, which is the signal that a bound was stale when the
        // plan was made. Folding the two together would hide exactly that.
        $movement = self::movement()
            ->record(self::event('evt-1'), self::obligation(), self::gbp('90.00'))
            ->spill(self::event('evt-2'), self::gbp('30.00'));

        self::assertTrue($movement->recorded->isEqualTo(self::gbp('90.00')));
        self::assertTrue($movement->excess->isEqualTo(self::gbp('30.00')));
        self::assertTrue($movement->accounted()->isEqualTo(self::gbp('120.00')));
        self::assertTrue($movement->isAccounted());
    }

    #[Test]
    public function amountsAccumulateAcrossDISTINCTFacts(): void
    {
        $movement = self::movement()
            ->record(self::event('evt-1'), self::obligation(), self::gbp('40.00'))
            ->record(self::event('evt-2'), self::obligation(), self::gbp('50.00'));

        self::assertTrue($movement->recorded->isEqualTo(self::gbp('90.00')));
        self::assertFalse($movement->isAccounted(), 'still 30.00 unexplained');
    }

    #[Test]
    public function aRedeliveredRecordIsNotCountedTwice(): void
    {
        // The blocker this pins. Blind accumulation would make a redelivered 90-of-120 read
        // as 180 — and with a `>=` completion test the movement would settle on it, BEFORE
        // the 30 spill arrived, resolving the distribution on money that never landed.
        $once = self::movement()->record(self::event('evt-1'), self::obligation(), self::gbp('90.00'));

        $twice = $once->record(self::event('evt-1'), self::obligation(), self::gbp('90.00'));

        self::assertTrue($twice->recorded->isEqualTo(self::gbp('90.00')));
        self::assertFalse($twice->isAccounted(), 'the 30.00 spill is still outstanding');
        self::assertTrue($twice->hasAccountedFor(self::event('evt-1')));
        self::assertFalse($twice->hasAccountedFor(self::event('evt-2')));
    }

    #[Test]
    public function aRedeliveredSpillIsNotCountedTwice(): void
    {
        $once = self::movement()
            ->record(self::event('evt-1'), self::obligation(), self::gbp('90.00'))
            ->spill(self::event('evt-2'), self::gbp('30.00'));

        $twice = $once->spill(self::event('evt-2'), self::gbp('30.00'));

        self::assertTrue($twice->excess->isEqualTo(self::gbp('30.00')));
        self::assertTrue($twice->accounted()->isEqualTo(self::gbp('120.00')));
        self::assertTrue($twice->isAccounted());
    }

    #[Test]
    public function aFactRecordedAgainstAnotherObligationIsNotCounted(): void
    {
        // An allocation recorded elsewhere says nothing about THIS offer.
        $movement = self::movement()->record(self::event('evt-1'), self::obligation('order-2'), self::gbp('120.00'));

        self::assertTrue($movement->recorded->isZero());
        self::assertFalse($movement->hasAccountedFor(self::event('evt-1')));
    }

    #[Test]
    public function anOverCountCanNeverLookLikeCompletion(): void
    {
        // Exact, never `>=`: an over-count is a symptom of double-counting, and treating it
        // as completion is what let a duplicate resolve a distribution early.
        $over = self::movement()
            ->record(self::event('evt-1'), self::obligation(), self::gbp('90.00'))
            ->record(self::event('evt-2'), self::obligation(), self::gbp('90.00'));

        self::assertTrue($over->accounted()->isEqualTo(self::gbp('180.00')));
        self::assertFalse($over->isAccounted());
    }

    #[Test]
    public function aMovementIsAccountedForOnlyOnceTheWholeOfferIsExplained(): void
    {
        // The boundary this whole mechanism exists for.
        self::assertFalse(
            self::movement()->record(self::event(), self::obligation(), self::gbp('119.99'))->isAccounted(),
        );
        self::assertTrue(
            self::movement()->record(self::event(), self::obligation(), self::gbp('120.00'))->isAccounted(),
        );
        self::assertFalse(
            self::movement()->record(self::event(), self::obligation(), self::gbp('120.01'))->isAccounted(),
            'more than was asked for is a double-count, not completion',
        );
    }

    #[Test]
    public function aReversalMustMatchTheObligationAndAmountItWasCommandedFor(): void
    {
        // Stream identity alone is too weak: the same source can reverse against the same
        // stream more than once, and a mismatched fact would tick off a command it has
        // nothing to do with.
        $movement = self::movement();

        self::assertTrue($movement->matchesExactly(self::obligation(), self::gbp('120.00')));
        self::assertFalse($movement->matchesExactly(self::obligation(), self::gbp('119.99')));
        self::assertFalse($movement->matchesExactly(self::obligation('order-2'), self::gbp('120.00')));
        self::assertFalse($movement->matchesExactly(
            ObligationRef::forLine(self::order(), LineId::fromString('line-1')),
            self::gbp('120.00'),
        ));
    }

    #[Test]
    public function aMovementIsImmutable(): void
    {
        $movement = self::movement();

        $movement->record(self::event('evt-record'), $movement->obligation, self::gbp('120.00'));
        $movement->spill(self::event('evt-spill'), self::gbp('120.00'));

        self::assertTrue($movement->accounted()->isZero());
    }

    // -------------------------------------------------------- SavedProcess --

    #[Test]
    public function aSaveReportsTheVersionTheProcessNowSitsAt(): void
    {
        $key = new ProcessStateKey(
            ProcessType::fromString('lender_advance'),
            TenantId::fromString('acme'),
            CorrelationId::fromString('corr-1'),
        );

        $saved = new SavedProcess($key, 3);

        self::assertTrue($saved->key->equals($key));
        self::assertSame(3, $saved->version);
    }

    // ------------------------------------------- Accumulating an expectation --

    #[Test]
    public function raisingAnExpectationAddsToWhatIsStillOwedAnExplanation(): void
    {
        // A partially-captured authorization is captured again: both offers go to one obligation
        // on one stream, so their facts are indistinguishable and the offers are accumulated.
        $movement = PendingMovement::of(self::order(), self::obligation(), Money::of('40.00', 'GBP'));

        $grown = $movement->expecting(Money::of('60.00', 'GBP'));

        self::assertTrue($grown->expected->isEqualTo(Money::of('100.00', 'GBP')));
        self::assertFalse($grown->isAccounted());
    }

    #[Test]
    public function raisingAnExpectationKeepsWhatHasAlreadyBeenExplained(): void
    {
        $movement = PendingMovement::of(self::order(), self::obligation(), Money::of('40.00', 'GBP'))->record(
            EventId::fromString('evt-recorded-1'),
            self::obligation(),
            Money::of('40.00', 'GBP'),
        );

        self::assertTrue($movement->isAccounted());

        $grown = $movement->expecting(Money::of('60.00', 'GBP'));

        // The first capture stays explained; only the second is now outstanding.
        self::assertTrue($grown->recorded->isEqualTo(Money::of('40.00', 'GBP')));
        self::assertFalse($grown->isAccounted());

        $grown = $grown->record(EventId::fromString('evt-recorded-2'), self::obligation(), Money::of('60.00', 'GBP'));

        self::assertTrue($grown->isAccounted());
    }

    #[Test]
    public function raisingAnExpectationDoesNotForgetTheFactsAlreadyCounted(): void
    {
        // Clearing the dedupe record would let a fact already folded in be counted again the
        // moment a second capture grew the expectation.
        $movement = PendingMovement::of(self::order(), self::obligation(), Money::of('40.00', 'GBP'))->record(
            EventId::fromString('evt-recorded-1'),
            self::obligation(),
            Money::of('40.00', 'GBP'),
        )->expecting(Money::of('60.00', 'GBP'));

        self::assertTrue($movement->hasAccountedFor(EventId::fromString('evt-recorded-1')));

        $redelivered = $movement->record(
            EventId::fromString('evt-recorded-1'),
            self::obligation(),
            Money::of('40.00', 'GBP'),
        );

        self::assertTrue($redelivered->recorded->isEqualTo(Money::of('40.00', 'GBP')));
    }

    #[Test]
    public function raisingAnExpectationCarriesTheSpillAlreadySeen(): void
    {
        $movement = PendingMovement::of(self::order(), self::obligation(), Money::of('40.00', 'GBP'))->spill(
            EventId::fromString('evt-spilled'),
            Money::of('10.00', 'GBP'),
        )->expecting(Money::of('60.00', 'GBP'));

        self::assertTrue($movement->excess->isEqualTo(Money::of('10.00', 'GBP')));
        self::assertTrue($movement->accounted()->isEqualTo(Money::of('10.00', 'GBP')));
    }
}
