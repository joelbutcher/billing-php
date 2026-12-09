<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Testing\Scenario;

use EventSauce\EventSourcing\AggregateRoot;
use EventSauce\EventSourcing\AggregateRootId;
use Generator;
use LogicException;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\AssertionFailedError;
use Psl\Iter;
use Psl\Str;
use Psl\Vec;
use Throwable;

/**
 * A given/when/then DSL for asserting what an event-sourced aggregate root
 * *records*, rather than what it returns.
 *
 * Concrete roots guard an invariant and then record an event, so the observable
 * outcome of a command is either a list of released events or a refusal. This
 * scenario makes both assertable with no repository, message store or double:
 *
 *     ->given(...prior events...)                     // replayed to rebuild state
 *     ->when(static fn($root) => $root->command(...))  // the interaction under test
 *     ->then(...expected new events...)               // what it recorded
 *     ->andState(static fn($root) => ...)             // and the state it left behind
 *
 * Two behaviours are load-bearing:
 *
 * - `given()` events are replayed through the root's `apply*` methods, never
 *   through `recordThat()`, so rebuilt history is *not* reported as newly
 *   released. Only what `when()` provokes is.
 * - A `when()` that throws is captured rather than propagated. That is what lets
 *   a refusal be asserted by type and message via {@see self::thenFailsWith()}
 *   instead of making every caller wrap the interaction in its own try/catch. The
 *   one exception is a PHPUnit failure raised inside the interaction, which
 *   propagates — capturing it would hide the diff behind a type mismatch.
 *
 * Three interactions exist, because a root can be reached three ways:
 *
 * - {@see self::when()} — a command against a root rebuilt from `given()`.
 * - {@see self::whenCreating()} — a static factory, which produces the root rather
 *   than receiving one.
 * - no interaction at all — {@see self::thenState()} asserts how `given()` folds,
 *   and {@see self::thenReplayFailsWith()} that it refuses to fold.
 *
 * @template T of AggregateRoot<AggregateRootId>
 */
final class AggregateScenario
{
    /** @var list<object> */
    private array $given = [];

    /** @var list<object> */
    private array $released = [];

    /**
     * The refusal the interaction threw, held so a `then*()` can assert on it.
     * Null before an interaction runs, and after one that completed.
     */
    private ?Throwable $refusal = null;

    /**
     * The root the interaction ran against, held so {@see self::andState()} can
     * assert on the state it was left in. Null until `when()` runs, and still null
     * after a {@see self::whenCreating()} that refused — a static factory that throws
     * never hands back its instance.
     *
     * @var T|null
     */
    private ?AggregateRoot $root = null;

    /**
     * Whether an interaction has run at all, which `$root !== null` cannot answer: a
     * refusing creating command runs but yields no root.
     */
    private bool $interactionRan = false;

    /**
     * Whether `$released` reflects a buffer this scenario actually read.
     *
     * False in exactly one case: a {@see self::whenCreating()} interaction that threw.
     * The instance died inside the factory, so anything it recorded before throwing is
     * unreachable — and an empty `$released` then means "never read", not "nothing
     * recorded". {@see self::thenFailsWith()} must not assert on it, or it would
     * report the guard-before-record invariant as verified when nothing checked it.
     */
    private bool $bufferObservable = true;

    /**
     * @param class-string<T> $aggregateRootClass
     */
    private function __construct(
        private readonly string $aggregateRootClass,
        private readonly AggregateRootId $aggregateRootId,
    ) {}

    /**
     * @template TAggregateRoot of AggregateRoot<AggregateRootId>
     *
     * @param class-string<TAggregateRoot> $aggregateRootClass
     *
     * @return self<TAggregateRoot>
     */
    public static function for(string $aggregateRootClass, AggregateRootId $aggregateRootId): self
    {
        return new self($aggregateRootClass, $aggregateRootId);
    }

    /**
     * Prior events, replayed to rebuild the state the interaction is judged
     * against. Repeated calls accumulate rather than replace.
     *
     * @return self<T>
     */
    public function given(object ...$events): self
    {
        $this->given = Vec\concat($this->given, $events);

        return $this;
    }

    /**
     * Runs the interaction against a root rebuilt from `given()`, capturing both
     * the events it recorded and the refusal it threw, if any.
     *
     * Events are released even when the interaction throws: a root that records
     * before refusing is a bug worth seeing in the failure output rather than
     * one this helper hides.
     *
     * A PHPUnit failure raised *inside* the interaction propagates rather than being
     * captured as a refusal. Asserting within `when()` is the documented pattern for a
     * command that answers with a `Result` rather than throwing, and capturing the
     * failure would replace the string or value diff — the only useful part of the
     * output — with "…ExpectationFailedException is not an instance of DomainException".
     * Skips and incomplete markers ride the same base class and propagate for the same
     * reason.
     *
     * @param callable(T): mixed $interaction
     *
     * @return self<T>
     */
    public function when(callable $interaction): self
    {
        $root = $this->reconstitute();
        $this->refusal = null;
        $this->root = $root;
        $this->interactionRan = true;
        $this->bufferObservable = true;

        try {
            $interaction($root);
        } catch (AssertionFailedError $failure) {
            throw $failure;
        } catch (Throwable $refusal) {
            $this->refusal = $refusal;
        }

        $this->released = Vec\values($root->releaseEvents());

        return $this;
    }

    /**
     * Runs a *creating* command — a static factory such as `Order::draft()`
     * or `Payment::initiate()` — and captures what the root it returns
     * recorded.
     *
     * `when()` cannot run these, because it needs a root to hand the interaction and a
     * creating command is the thing that produces one. Use this for every static
     * factory, such as `LenderAdvance::fund()`, however many events it
     * records in one stroke.
     *
     * `given()` is rejected rather than ignored: a creating command has no prior stream
     * by definition, so a `given()` before one is a mistake about what is being tested.
     *
     * One asymmetry is unavoidable and matters. On a *refusing* path the factory throws
     * instead of returning, so its half-built instance is unreachable and anything it
     * recorded before throwing died with it. {@see self::thenFailsWith()} therefore
     * asserts the type and message of a creating refusal but *cannot* assert that it
     * recorded nothing, and says so rather than passing a vacuous check. Guard before
     * `new self(...)` in a static factory is consequently a review-time rule, not a
     * tested one — which is the strongest reason to keep creating commands thin.
     *
     * @param callable(): T $creation
     *
     * @return self<T>
     */
    public function whenCreating(callable $creation): self
    {
        if ($this->given !== []) {
            throw new LogicException(
                'A creating command has no prior stream, so given() cannot precede whenCreating(). '
                . 'Use when() to run a command against a root rebuilt from prior events.',
            );
        }

        $this->refusal = null;
        $this->root = null;
        $this->released = [];
        $this->interactionRan = true;
        $this->bufferObservable = true;

        try {
            $root = $creation();
        } catch (AssertionFailedError $failure) {
            throw $failure;
        } catch (Throwable $refusal) {
            $this->refusal = $refusal;
            $this->bufferObservable = false;

            return $this;
        }

        $this->root = $root;
        $this->released = Vec\values($root->releaseEvents());

        return $this;
    }

    /**
     * Asserts the interaction recorded exactly these events, in this order.
     *
     * Compared by value, not identity: the expectation is constructed by the
     * caller and can never be the instance the root recorded.
     *
     * Called with no expected events it is {@see self::thenNothingHappened()} spelled
     * differently, and requires an interaction for the same reason.
     *
     * @return self<T>
     */
    public function then(object ...$expectedEvents): self
    {
        $this->assertInteractionRan('then()');
        $this->assertCompleted();

        Assert::assertEquals(Vec\values($expectedEvents), $this->released);

        return $this;
    }

    /**
     * Asserts the interaction was a no-op — it neither recorded nor refused.
     *
     * Redelivery tolerance depends on this being assertable: a message that
     * changes nothing must leave no trace.
     *
     * An interaction is a precondition rather than a formality. "Nothing happened" is
     * only a finding if something was attempted, and `$released` starts empty, so a
     * scenario that forgot its `when()` would otherwise pass on a buffer nothing had the
     * chance to fill, reporting redelivery tolerance for a command that was never
     * called. Without an interaction this throws a `LogicException` instead.
     *
     * @return self<T>
     */
    public function thenNothingHappened(): self
    {
        $this->assertInteractionRan('thenNothingHappened()');
        $this->assertCompleted();

        Assert::assertSame([], $this->released, 'Expected the interaction to record no events.');

        return $this;
    }

    /**
     * Asserts the interaction refused, by exception type, and that the refusal
     * left no trace.
     *
     * The second half is not a convenience — it is the invariant. A throw in this
     * package means *programmer error* (expected outcomes are values: see
     * `Result<…, BalanceRejection>`), so an event recorded on a path that throws is
     * a bug encoded as permanent history. Events are immutable and their
     * serialized names are permanent identifiers, so that is the one class of
     * defect a later deploy cannot fix — only a compensating event can, and the
     * scar stays in the event-name map forever.
     *
     * Nothing else can catch it. When the command throws, the caller never reaches
     * `persist()`, so no runtime hook fires; when a caller catches the refusal and
     * persists anyway — a unit of work, or a handler translating the exception into
     * a rejection — the repository cannot tell a leaked event from a legitimate
     * one, because `releaseEvents()` hands back an undifferentiated array. This
     * assertion is the automated check on guard-before-record ordering, so assert
     * every refusal with it rather than with `expectException()`, which ends the test
     * at the throw and never sees the buffer.
     *
     * A command that must leave a fact behind whatever the outcome should record it
     * from its own command, or record both facts and answer with a `Result` — as
     * `ingestGatewayApplication()` does. Never a `throw` after a `recordThat()`.
     *
     * Pass `$expectedMessage` to check *which* guard fired whenever a root's refusals
     * are told apart only by their message: an over-summing split, a slice crossing
     * orders and a slice for a line outside the breakdown are all `DomainException`.
     * It matches on substring, as `expectExceptionMessage()` does, so a
     * distinguishing clause is enough:
     *
     *     ->thenFailsWith(DomainException::class, 'lines are frozen once placed')
     *
     * Do not wrap the interaction in your own try/catch instead. That asserts inside
     * `when()`, where the wrapper's own failure is caught as the refusal and the
     * message diff never reaches the output, and it asserts nothing at all when the
     * interaction unexpectedly completes.
     *
     * @param class-string<Throwable> $expected
     * @param ?string $expectedMessage a substring the refusal's message must contain,
     *                                 or null to assert the type alone
     *
     * @return self<T>
     */
    public function thenFailsWith(string $expected, ?string $expectedMessage = null): self
    {
        self::rejectAnEmptyExpectedMessage($expectedMessage);
        $this->assertInteractionRan('thenFailsWith()');

        $refusal = $this->refusal;

        if ($refusal === null) {
            Assert::fail(Str\format('Expected the interaction to fail with %s, but it completed.', $expected));
        }

        Assert::assertInstanceOf($expected, $refusal);

        // Skipped only for a refusing creating command, whose buffer died with the
        // instance the factory never returned. Asserting an empty `$released` there
        // would claim the invariant was checked when nothing read a buffer at all.
        if ($this->bufferObservable) {
            Assert::assertSame(
                [],
                $this->released,
                'Expected the refusal to record nothing, but the root recorded before refusing. '
                . 'Guard first, record last — an event released alongside a refusal is a half-committed command.',
            );
        }

        if ($expectedMessage !== null) {
            Assert::assertStringContainsString($expectedMessage, $refusal->getMessage());
        }

        return $this;
    }

    /**
     * Asserts on the state the interaction left the root in.
     *
     * Recorded events are the primary outcome, but they are only half of what a
     * command method is responsible for: the matching `apply*` has to fold that
     * event into state correctly, and a `given()` replay is the only thing that
     * proves it does. This runs after the interaction, against the same root, so
     * both halves are asserted in one scenario.
     *
     * Chains after a `then*()` — including {@see self::thenFailsWith()}, where
     * "the refusal changed nothing" is usually the point:
     *
     *     ->when(static fn($balance) => $balance->debit($tooMuch))
     *     ->thenFailsWith(DomainException::class)
     *     ->andState(static fn($balance) => self::assertInternal($balance, '20.00'));
     *
     * @param callable(T): void $assertions
     *
     * @return self<T>
     */
    public function andState(callable $assertions): self
    {
        if ($this->root === null) {
            throw new LogicException(
                $this->interactionRan
                    ? 'The creating command refused, so it returned no root to assert state on. A static factory '
                    . 'that throws never hands back its instance.'
                    : 'An interaction must run before its state can be asserted — call when() first.',
            );
        }

        $assertions($this->root);

        return $this;
    }

    /**
     * Asserts on the events the interaction released, as objects.
     *
     * {@see self::then()} is the assertion that belongs in almost every test, because
     * it pins the whole buffer exhaustively and by value. This exists for the case
     * `then()` cannot serve: an event that is itself *input* to something else under
     * test, such as `PaymentTransactionFactory::fromCaptured()`. Without it a test has
     * to rebuild the event by hand and feed the factory its own construction rather
     * than the root's output, so the factory is driven by the test's belief about what
     * was recorded instead of the recording.
     *
     * Prefer chaining it after `then()` rather than instead of it — `then()` proves the
     * buffer is exactly what was expected, and this reaches into the proven buffer.
     *
     * @param callable(list<object>): void $assertions
     *
     * @return self<T>
     */
    public function andReleased(callable $assertions): self
    {
        if (!$this->interactionRan) {
            throw new LogicException(
                'An interaction must run before its released events can be asserted — call when() first.',
            );
        }

        if (!$this->bufferObservable) {
            throw new LogicException(
                'The creating command refused, so its released events are unreachable — the instance died '
                . 'inside the factory. Assert the refusal with thenFailsWith() instead.',
            );
        }

        $assertions($this->released);

        return $this;
    }

    /**
     * Asserts on the state `given()` rebuilds, with no interaction at all.
     *
     * Proving that an `apply*` method folds an event into state correctly is half of
     * what this DSL is for, and it does not need a command: a context whose events
     * arrive by replay — or a reader that simply exposes what a prior fact seeded — has
     * nothing to put in `when()`. Use this rather than faking an interaction with
     * `when(static fn() => null)`, which reads as though something happened.
     *
     * Each call replays a fresh root, so this composes with a later `when()` rather
     * than competing with it.
     *
     * @param callable(T): void $assertions
     *
     * @return self<T>
     */
    public function thenState(callable $assertions): self
    {
        if ($this->interactionRan) {
            throw new LogicException(
                'thenState() asserts the state given() rebuilds, before any interaction. '
                . 'Use andState() to assert the state an interaction left behind.',
            );
        }

        $assertions($this->reconstitute());

        return $this;
    }

    /**
     * Asserts that replaying `given()` refuses — that the stream itself is rejected.
     *
     * An `apply*` method may guard as well as fold: `Ledger` throws on a
     * stream that opened one account code with two classifications, because that
     * history cannot be reduced to a coherent state. Replay happens before any
     * interaction, outside `when()`'s capture, so a guard like that can only be
     * asserted here.
     *
     * There is no recorded-nothing half to assert here, and its absence is not an
     * omission: replay drives `apply*` directly and never touches `recordThat()`, so no
     * buffer exists to leak into.
     *
     * @param class-string<Throwable> $expected
     * @param ?string $expectedMessage a substring the refusal's message must contain,
     *                                 or null to assert the type alone
     *
     * @return self<T>
     */
    public function thenReplayFailsWith(string $expected, ?string $expectedMessage = null): self
    {
        self::rejectAnEmptyExpectedMessage($expectedMessage);

        if ($this->interactionRan) {
            throw new LogicException(
                'thenReplayFailsWith() asserts that given() cannot be replayed, so no interaction can have run. '
                . 'A stream that refuses replay never produces a root to run one against.',
            );
        }

        try {
            $this->reconstitute();
        } catch (AssertionFailedError $failure) {
            throw $failure;
        } catch (Throwable $refusal) {
            Assert::assertInstanceOf($expected, $refusal);

            if ($expectedMessage !== null) {
                Assert::assertStringContainsString($expectedMessage, $refusal->getMessage());
            }

            return $this;
        }

        Assert::fail(Str\format(
            'Expected replaying the given events to fail with %s, but the stream replayed cleanly.',
            $expected,
        ));
    }

    /**
     * Every string contains the empty string, so `''` would assert nothing while
     * reading as an assertion — the one way to use these message arguments and be
     * worse off than omitting them.
     */
    private static function rejectAnEmptyExpectedMessage(?string $expectedMessage): void
    {
        if ($expectedMessage !== '') {
            return;
        }

        throw new LogicException(
            'An expected refusal message must not be empty: every message contains the empty string, '
            . 'so the assertion would pass vacuously. Pass null to assert the type alone.',
        );
    }

    /**
     * An expectation about a buffer is meaningless until something has had the chance
     * to fill it. This is a `LogicException` and not a failed assertion for the same
     * reason `andState()` before an interaction is: the scenario is malformed, not the
     * subject wrong, and a test that asserts on an interaction it never ran is a bug in
     * the test rather than a finding about the root.
     */
    private function assertInteractionRan(string $assertion): void
    {
        if ($this->interactionRan) {
            return;
        }

        throw new LogicException(Str\format(
            '%s asserts what an interaction left behind, but no interaction ran — call when() or '
            . 'whenCreating() first. Use thenState() to assert how given() folds with no interaction at all.',
            $assertion,
        ));
    }

    /**
     * A refusal makes any event expectation meaningless, so surface it as the
     * failure rather than reporting a confusing empty-versus-expected diff.
     */
    private function assertCompleted(): void
    {
        if ($this->refusal === null) {
            return;
        }

        Assert::fail(Str\format(
            'Expected the interaction to record events, but it failed with %s: %s',
            $this->refusal::class,
            $this->refusal->getMessage(),
        ));
    }

    /**
     * @return T
     */
    private function reconstitute(): AggregateRoot
    {
        $aggregateRootClass = $this->aggregateRootClass;

        return $aggregateRootClass::reconstituteFromEvents($this->aggregateRootId, $this->replay());
    }

    /**
     * EventSauce reads the rebuilt version from the generator's return value, so
     * the replay reports how many prior events it yielded.
     *
     * @return Generator<int, object, void, int>
     */
    private function replay(): Generator
    {
        yield from $this->given;

        return Iter\count($this->given);
    }
}
