<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Testing\Scenario;

use DomainException;
use JoelButcher\Billing\Testing\Scenario\AggregateScenario;
use JoelButcher\Billing\Tests\Unit\Testing\Scenario\Fixtures\Counter;
use JoelButcher\Billing\Tests\Unit\Testing\Scenario\Fixtures\CounterId;
use JoelButcher\Billing\Tests\Unit\Testing\Scenario\Fixtures\Incremented;
use JoelButcher\Billing\Tests\Unit\Testing\Scenario\Fixtures\LeakyCounter;
use LogicException;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversNothing]
final class AggregateScenarioTest extends TestCase
{
    #[Test]
    public function whenAnInteractionRecordsAnEventThenAssertsItWasReleased(): void
    {
        $this
            ->scenario()
            ->when(static fn(Counter $counter) => $counter->increment(5))
            ->then(new Incremented(5));
    }

    #[Test]
    public function givenPriorEventsAreReplayedToRebuildStateBeforeTheInteraction(): void
    {
        $this
            ->scenario()
            ->given(new Incremented(2), new Incremented(3))
            ->when(static function (Counter $counter): void {
                self::assertSame(5, $counter->total());
                $counter->increment(1);
            })
            ->then(new Incremented(1));
    }

    #[Test]
    public function givenEventsAreNotThemselvesTreatedAsNewlyReleasedEvents(): void
    {
        $this
            ->scenario()
            ->given(new Incremented(2))
            ->when(static fn(Counter $counter) => $counter->increment(4))
            ->then(new Incremented(4));
    }

    #[Test]
    public function anInteractionThatRecordsNothingIsAssertableAsSuch(): void
    {
        $this
            ->scenario()
            ->given(new Incremented(1))
            ->when(static fn(Counter $counter) => $counter->total())
            ->thenNothingHappened();
    }

    #[Test]
    public function anInteractionThatViolatesAnInvariantIsAssertableByExceptionType(): void
    {
        $this
            ->scenario()
            ->when(static fn(Counter $counter) => $counter->increment(0))
            ->thenFailsWith(DomainException::class);
    }

    #[Test]
    public function thenFailsWhenTheReleasedEventsDoNotMatch(): void
    {
        $this->expectException(AssertionFailedError::class);

        $this
            ->scenario()
            ->when(static fn(Counter $counter) => $counter->increment(5))
            ->then(new Incremented(6));
    }

    #[Test]
    public function thenFailsWhenTheInteractionThrewInsteadOfRecording(): void
    {
        $this->expectException(AssertionFailedError::class);

        $this
            ->scenario()
            ->when(static fn(Counter $counter) => $counter->increment(0))
            ->then(new Incremented(1));
    }

    #[Test]
    public function thenNothingHappenedFailsWhenAnEventWasRecorded(): void
    {
        $this->expectException(AssertionFailedError::class);

        $this
            ->scenario()
            ->when(static fn(Counter $counter) => $counter->increment(1))
            ->thenNothingHappened();
    }

    /**
     * "Nothing happened" is only a finding if something was attempted. Without this
     * guard a scenario that forgot its `when()` asserted an empty buffer that no
     * interaction had ever had the chance to fill, and reported the absence of an
     * event as proof of redelivery tolerance.
     */
    #[Test]
    public function thenNothingHappenedBeforeAnInteractionIsAProgrammerError(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('no interaction ran');

        $this->scenario()->given(new Incremented(1))->thenNothingHappened();
    }

    /**
     * `then()` with no expected events is `thenNothingHappened()` spelled differently,
     * and was vacuous in the same way. The guard belongs to both or to neither.
     */
    #[Test]
    public function thenBeforeAnInteractionIsAProgrammerError(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('no interaction ran');

        $this->scenario()->given(new Incremented(1))->then();
    }

    /**
     * The invariant, and the only automated check on it that exists: the roots live
     * in `Infra`, which is outside both the coverage and the mutation gate.
     */
    #[Test]
    public function thenFailsWithRejectsARootThatRecordedBeforeRefusing(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('Expected the refusal to record nothing');

        AggregateScenario::for(LeakyCounter::class, CounterId::fromString('leaky-1'))->when(
            static fn(LeakyCounter $counter) => $counter->incrementThenRefuse(5),
        )->thenFailsWith(DomainException::class);
    }

    /**
     * The refusal was of the expected type, so a type-only assertion passed happily
     * before this check existed — which is precisely how the ordering bug hid.
     */
    #[Test]
    public function theLeakedEventHasAlreadyMovedStateByTheTimeTheRefusalIsRaised(): void
    {
        AggregateScenario::for(LeakyCounter::class, CounterId::fromString('leaky-1'))->when(
            static fn(LeakyCounter $counter) => $counter->incrementThenRefuse(5),
        )->andState(static fn(LeakyCounter $counter) => self::assertSame(5, $counter->total()));
    }

    #[Test]
    public function andStateAssertsAgainstTheStateTheInteractionLeftBehind(): void
    {
        $this
            ->scenario()
            ->given(new Incremented(2))
            ->when(static fn(Counter $counter) => $counter->increment(3))
            ->then(new Incremented(3))
            ->andState(static fn(Counter $counter) => self::assertSame(5, $counter->total()));
    }

    #[Test]
    public function andStateChainsAfterARefusalSoTheUnchangedStateIsAssertable(): void
    {
        $this
            ->scenario()
            ->given(new Incremented(2))
            ->when(static fn(Counter $counter) => $counter->increment(0))
            ->thenFailsWith(DomainException::class)
            ->andState(static fn(Counter $counter) => self::assertSame(2, $counter->total()));
    }

    #[Test]
    public function andStateFailsWhenTheStateAssertionDoesNotHold(): void
    {
        $this->expectException(AssertionFailedError::class);

        $this
            ->scenario()
            ->when(static fn(Counter $counter) => $counter->increment(1))
            ->andState(static fn(Counter $counter) => self::assertSame(2, $counter->total()));
    }

    #[Test]
    public function andStateBeforeAnInteractionIsAProgrammerError(): void
    {
        $this->expectException(LogicException::class);

        $this
            ->scenario()
            ->given(new Incremented(1))
            ->andState(static fn(Counter $counter) => self::assertSame(1, $counter->total()));
    }

    #[Test]
    public function thenFailsWithFailsWhenNoExceptionWasThrown(): void
    {
        $this->expectException(AssertionFailedError::class);

        $this
            ->scenario()
            ->when(static fn(Counter $counter) => $counter->increment(1))
            ->thenFailsWith(DomainException::class);
    }

    /**
     * Without this guard, a scenario that forgot its `when()` was told the
     * interaction "completed" — the wrong diagnosis, since none ran at all. That
     * sends a test author looking at the aggregate instead of at the missing
     * `when()`. `then()` and `thenNothingHappened()` already carry this guard;
     * this pins that `thenFailsWith()` reports the same "no interaction ran"
     * programmer error rather than a false "it completed".
     */
    #[Test]
    public function thenFailsWithBeforeAnInteractionIsAProgrammerError(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('no interaction ran');

        $this->scenario()->given(new Incremented(1))->thenFailsWith(DomainException::class);
    }

    /**
     * The type alone is a weak assertion in a context whose guards all throw the same
     * class, so the message is what pins *which* guard fired.
     */
    #[Test]
    public function thenFailsWithPinsWhichGuardFiredWhenGivenAnExpectedMessage(): void
    {
        $this
            ->scenario()
            ->when(static fn(Counter $counter) => $counter->increment(0))
            ->thenFailsWith(DomainException::class, 'incremented by a positive amount');
    }

    #[Test]
    public function thenFailsWithFailsWhenTheRefusalCarriesADifferentMessage(): void
    {
        $this->expectException(AssertionFailedError::class);

        $this
            ->scenario()
            ->when(static fn(Counter $counter) => $counter->increment(0))
            ->thenFailsWith(DomainException::class, 'a counter cannot be decremented');
    }

    /**
     * Every string contains the empty string, so `''` would assert nothing while
     * looking like an assertion — the failure mode the parameter exists to prevent.
     */
    #[Test]
    public function anEmptyExpectedRefusalMessageIsAProgrammerError(): void
    {
        $this->expectException(LogicException::class);

        $this
            ->scenario()
            ->when(static fn(Counter $counter) => $counter->increment(0))
            ->thenFailsWith(DomainException::class, '');
    }

    // --- when(): PHPUnit's own failures propagate --------------------------

    /**
     * Asserting inside `when()` is the documented pattern for a command that answers
     * with a `Result` rather than throwing. Capturing the failure would report it as
     * "ExpectationFailedException is not an instance of DomainException" and lose the
     * diff, so it propagates with its message intact.
     */
    #[Test]
    public function anAssertionFailureInsideTheInteractionPropagatesWithItsOwnDiagnostic(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('the Result was not what we expected');

        $this
            ->scenario()
            ->when(static function (Counter $counter): void {
                $counter->increment(1);

                self::fail('the Result was not what we expected');
            })
            ->then(new Incremented(1));
    }

    // --- whenCreating(): static factories ---------------------------------

    #[Test]
    public function whenCreatingAssertsWhatACreatingCommandRecordsAndTheStateItReturns(): void
    {
        $this
            ->scenario()
            ->whenCreating(static fn(): Counter => Counter::startWith(CounterId::fromString('counter-1'), 7))
            ->then(new Incremented(7))
            ->andState(static fn(Counter $counter) => self::assertSame(7, $counter->total()));
    }

    #[Test]
    public function whenCreatingAssertsARefusalByTypeAndMessage(): void
    {
        $this
            ->scenario()
            ->whenCreating(static fn(): Counter => Counter::startWith(CounterId::fromString('counter-1'), 0))
            ->thenFailsWith(DomainException::class, 'must start from a positive amount');
    }

    /**
     * A prior stream and a creating command are contradictory: the command is what
     * brings the stream into being. Rejecting it beats silently ignoring the `given()`.
     */
    #[Test]
    public function givenBeforeACreatingCommandIsAProgrammerError(): void
    {
        $this->expectException(LogicException::class);

        $this
            ->scenario()
            ->given(new Incremented(1))
            ->whenCreating(static fn(): Counter => Counter::startWith(CounterId::fromString('counter-1'), 7));
    }

    /**
     * The honest limit of the invariant rollout, pinned so nobody later mistakes it for
     * coverage. `LeakyCounter::createThenRefuse()` records *and then* throws — precisely
     * what `thenFailsWith()` catches for an instance command — yet this passes, because
     * the factory never returned the instance and the leaked event is unreachable.
     *
     * The assertion is therefore skipped rather than passed vacuously. Were it not
     * skipped, an empty `$released` would read as "recorded nothing" when in truth
     * nothing was ever read.
     */
    #[Test]
    public function aRefusingCreatingCommandCannotBeCheckedForALeakedEvent(): void
    {
        AggregateScenario::for(
            LeakyCounter::class,
            CounterId::fromString('leaky-1'),
        )->whenCreating(static fn(): LeakyCounter => LeakyCounter::createThenRefuse(
            CounterId::fromString('leaky-1'),
            5,
        ))->thenFailsWith(DomainException::class, 'the fact was already recorded');
    }

    #[Test]
    public function stateIsUnassertableAfterACreatingCommandRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('returned no root');

        $this
            ->scenario()
            ->whenCreating(static fn(): Counter => Counter::startWith(CounterId::fromString('counter-1'), 0))
            ->andState(static fn(Counter $counter) => self::assertSame(0, $counter->total()));
    }

    #[Test]
    public function releasedEventsAreUnassertableAfterACreatingCommandRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('unreachable');

        $this
            ->scenario()
            ->whenCreating(static fn(): Counter => Counter::startWith(CounterId::fromString('counter-1'), 0))
            ->andReleased(static fn(array $released) => self::assertSame([], $released));
    }

    // --- andReleased(): the recorded event as input elsewhere -------------

    /**
     * The case `then()` cannot serve: the recorded event is itself input to something
     * else under test, and rebuilding it by hand would drive that thing from the test's
     * belief about what was recorded rather than the recording.
     */
    #[Test]
    public function andReleasedExposesTheRecordedEventsAsObjects(): void
    {
        $this
            ->scenario()
            ->when(static fn(Counter $counter) => $counter->increment(3))
            ->then(new Incremented(3))
            ->andReleased(static function (array $released): void {
                self::assertCount(1, $released);
                self::assertInstanceOf(Incremented::class, $released[0]);
                self::assertSame(3, $released[0]->by);
            });
    }

    #[Test]
    public function andReleasedBeforeAnInteractionIsAProgrammerError(): void
    {
        $this->expectException(LogicException::class);

        $this
            ->scenario()
            ->given(new Incremented(1))
            ->andReleased(static fn(array $released) => self::assertSame([], $released));
    }

    // --- thenState(): the fold, with no interaction -----------------------

    #[Test]
    public function thenStateAssertsHowGivenEventsFoldWithNoInteractionAtAll(): void
    {
        $this
            ->scenario()
            ->given(new Incremented(2), new Incremented(3))
            ->thenState(static fn(Counter $counter) => self::assertSame(5, $counter->total()));
    }

    #[Test]
    public function thenStateFailsWhenTheFoldDoesNotProduceTheExpectedState(): void
    {
        $this->expectException(AssertionFailedError::class);

        $this
            ->scenario()
            ->given(new Incremented(2))
            ->thenState(static fn(Counter $counter) => self::assertSame(3, $counter->total()));
    }

    /**
     * Each call replays a fresh root, so pinning the fold composes with exercising a
     * command against it rather than competing.
     */
    #[Test]
    public function thenStateComposesWithALaterInteraction(): void
    {
        $this
            ->scenario()
            ->given(new Incremented(2))
            ->thenState(static fn(Counter $counter) => self::assertSame(2, $counter->total()))
            ->when(static fn(Counter $counter) => $counter->increment(3))
            ->then(new Incremented(3))
            ->andState(static fn(Counter $counter) => self::assertSame(5, $counter->total()));
    }

    #[Test]
    public function thenStateAfterAnInteractionIsAProgrammerError(): void
    {
        $this->expectException(LogicException::class);

        $this
            ->scenario()
            ->when(static fn(Counter $counter) => $counter->increment(1))
            ->thenState(static fn(Counter $counter) => self::assertSame(1, $counter->total()));
    }

    // --- thenReplayFailsWith(): a stream that cannot be folded ------------

    /**
     * `reconstitute()` runs outside `when()`'s try/catch, so before this existed an
     * `apply*` guard — `Ledger`'s conflicting-classification check, say —
     * could not be asserted through the DSL at all.
     */
    #[Test]
    public function aStreamThatCannotBeFoldedIsAssertableAsSuch(): void
    {
        $this
            ->scenario()
            ->given(new Incremented(2), new Incremented(0))
            ->thenReplayFailsWith(LogicException::class, 'stream is corrupt');
    }

    #[Test]
    public function thenReplayFailsWithFailsWhenTheStreamReplaysCleanly(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('replayed cleanly');

        $this->scenario()->given(new Incremented(2))->thenReplayFailsWith(LogicException::class);
    }

    #[Test]
    public function thenReplayFailsWithFailsWhenTheReplayRefusalCarriesADifferentMessage(): void
    {
        $this->expectException(AssertionFailedError::class);

        $this->scenario()->given(new Incremented(0))->thenReplayFailsWith(LogicException::class, 'no such wording');
    }

    #[Test]
    public function thenReplayFailsWithAfterAnInteractionIsAProgrammerError(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('no interaction can have run');

        $this
            ->scenario()
            ->when(static fn(Counter $counter) => $counter->increment(1))
            ->thenReplayFailsWith(LogicException::class);
    }

    #[Test]
    public function anEmptyExpectedReplayRefusalMessageIsAProgrammerError(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('must not be empty');

        $this->scenario()->given(new Incremented(0))->thenReplayFailsWith(LogicException::class, '');
    }

    /**
     * @return AggregateScenario<Counter>
     */
    private function scenario(): AggregateScenario
    {
        return AggregateScenario::for(Counter::class, CounterId::fromString('counter-1'));
    }
}
