# Testing

How to test your application against the core: the fakes the package ships, the scenario DSL for
aggregates, how to test a saga, and what to test in your own adapters.

- [The shipped fakes](#the-shipped-fakes)
- [Testing an aggregate](#testing-an-aggregate)
  - [The scenario DSL](#the-scenario-dsl)
  - [The direct style](#the-direct-style)
- [Testing a process manager](#testing-a-process-manager)
- [Testing your adapter](#testing-your-adapter)

How the package tests itself (its suites, coverage and mutation gates) is in
[contributing.md](contributing.md).

---

## The shipped fakes

`JoelButcher\Billing\Testing` is part of the package, not a dev-only extra, so your own test suite can
use it. It depends on nothing beyond the core and PHPUnit's assertion classes.

### In-memory ports

| Class | Implements | Extras |
|---|---|---|
| `InMemory\FrozenClock` | PSR-20 `ClockInterface` | `set(Instant)`, `advance(Duration)`, `instant()`. Starts at the Unix epoch unless you give it an instant. `now()` is microsecond-precise; `instant()` returns the exact `Instant` it holds. |
| `InMemory\SequentialIdGenerator` | `IdGenerator` | Deterministic, sortable, ULID-shaped ids from a counter. `new SequentialIdGenerator($from)` sets the start. |
| `InMemory\InMemoryIdempotencyGuard` | `IdempotencyGuard` | `hasClaimed(IdempotencyKey)` to assert a claim happened. |
| `InMemory\InMemoryDeadlineScheduler` | `DeadlineScheduler` | `isScheduled(DeadlineId)`, `pending()`, and `fire(DeadlineId)`, which returns the command and removes the timer. |
| `InMemory\InMemoryProcessStateStore` | `ProcessStateStore` | `outbox()` lists every committed effect once per `EffectKey`; `scopesIn(ProcessStateKey)` lists a workflow's stored instances for workflow-wide routing. Takes your saga factory's restore closure. |

`FrozenClock` and `SequentialIdGenerator` are what make assertions exact. Sagas derive deadline ids from
event ids, so with both under your control you can assert the *precise* id and the *precise* instant
instead of "something was scheduled". Anything that reads the clock through PSR-20, the gateway fakes'
acks included, sees microseconds, so compare those with `Instants::now($clock)` rather than
`$clock->instant()`, or freeze the clock on a whole microsecond. Give the same `FrozenClock` to EventSauce's
`DefaultHeadersDecorator`, so the time of recording moves with it too.

```php
$clock = new FrozenClock(Instant::of(1_767_225_600));
$scheduler = new InMemoryDeadlineScheduler();

// ...run the flow...

self::assertTrue($scheduler->isScheduled($expectedDeadlineId));

$clock->advance(Duration::ofDays(7));
$firing = $scheduler->fire($expectedDeadlineId);   // the DeadlineFired to hand back to the saga
```

`InMemoryProcessStateStore` saves what each process's `state()` returns and rebuilds the process on every
load through the closure you give it, normally the restore half of your saga factory:

```php
$store = new InMemoryProcessStateStore($sagas->restore(...));
```

So a saga that keeps something outside its state forgets it in your tests, as it would against a
database. The state object is kept as returned, so it must be immutable, as every shipped state is.

The package does **not** ship an `ObligationTargetResolver`. To run sagas end to end in a test, answer
fact requests from a projection of your own;
[examples/support/ReadModel.php](../examples/support/ReadModel.php) is a small in-memory one you can copy
as a starting point.

### Gateway fakes

Every gateway fake extends `Fakes\Gateway\RecordingGateway`, which supplies `provider()`, sequential
`ExternalRef`s and a decline switch:

```php
$acme = Provider::fromString('acme');
$gateway = new FakeInstantChargeGateway($acme);

$gateway->willAck();                    // the default: returns Ok(GatewayAck)
$gateway->willDecline(new GatewayError(
    provider:     $acme,
    code:         'card_declined',
    message:      'Your card was declined.',
    retryable:    false,
    providerCode: Some('card_declined'),
));
```

| Fake | Capabilities | Records |
|---|---|---|
| `FakeInstantChargeGateway` | `SupportsInstantCharge`, `SupportsRecurring` | `charges()`, `lastCharge()`, `recurringCharges()` |
| `FakeAuthorizeCaptureGateway` | `SupportsAuthorizeCapture`, `SupportsIncrementalAuthorization`, `SupportsAuthorizationReversal` | `authorizations()`, `captures()`, `voids()`, `increments()`, `authorizationReversals()` |
| `FakeMandateGateway` | `SupportsMandates` | `collections()`, plus `schemeConfirmation()` and `schemeFailure()` |
| `FakeRefundGateway` | `SupportsRefunds` | `refunds()` |
| `FakeCustomerBalanceGateway` | `SupportsCustomerBalance` | `credits()`, `debits()`, `fetches()` (takes a `Currency` as its second argument) |

Direct-debit outcomes arrive by webhook days after submission. `FakeMandateGateway::schemeConfirmation()`
and `schemeFailure()` build the `RawGatewayEvent` a scheme would send, so you can drive your webhook
translator without hand-building provider payloads.

`SimpleGatewayRegistry` is a working `GatewayRegistry`. It also refuses, at registration, an adapter
that does not implement the capability you register it under:

```php
$registry = new SimpleGatewayRegistry()
    ->register(SupportsInstantCharge::class, new FakeInstantChargeGateway($acme))
    ->register(SupportsRefunds::class, new FakeRefundGateway($acme));

$registry->forCapability(SupportsInstantCharge::class, $acme);   // the fake
$registry->forCapability(SupportsMandates::class, $acme);        // throws: nothing registered
```

---

## Testing an aggregate

Aggregates need no test doubles. Build one, call a command, and assert on what it recorded and the state
it is in.

### The scenario DSL

`Testing\Scenario\AggregateScenario` is the shortest route when the outcome you care about is what a
command **records**. It replays prior events through the aggregate, runs one interaction, and lets you
assert on the recorded events, the resulting state, or a refusal:

```php
use JoelButcher\Billing\Testing\Scenario\AggregateScenario;

AggregateScenario::for(CustomerBalance::class, CustomerBalanceId::fromString('bal-1'))
    ->given(new BalanceCredited(Money::of('20.00', 'GBP'), CreditOrigin::of(CreditSource::Goodwill)))
    ->when(static fn (CustomerBalance $balance) => $balance->debit(Money::of('5.00', 'GBP')))
    ->then(new BalanceDebited(Money::of('5.00', 'GBP')))
    ->andState(static fn (CustomerBalance $balance) => self::assertTrue(
        Money::of('15.00', 'GBP')->isEqualTo($balance->internalAvailableIn(Currency::of('GBP'))),
    ));
```

What it gives you over asserting on `releaseEvents()` by hand:

- **`given()` replays events.** Arranging state from events exercises the aggregate's replay methods,
  so one test pins both a command's event and the code that folds it back into state.
- **`then()` is exhaustive and ordered.** It compares the complete list of recorded events by value, so
  an extra event, a missing one or the wrong order all fail.
- **`thenNothingHappened()` asserts that a repeated command changed nothing**, which is how you test
  redelivery tolerance. It needs a `when()`: a scenario with no interaction throws a `LogicException`
  rather than passing, because an empty buffer that nothing had a chance to fill proves nothing.
- **`thenFailsWith()` asserts a refusal *and* that nothing was recorded.** It chains into `andState()`,
  so you can also assert that the state did not move. `expectException()` ends the test at the throw and
  can assert neither.

`given()` starts from an empty stream, which matches an aggregate created by a factory that records
nothing (such as `CustomerBalance::open()`). Where the creating command does record something,
for example `Refund::request()` recording `RefundRequested`, start the scenario from that
event.

#### Asserting a refusal

```php
AggregateScenario::for(Order::class, $orderId)
    ->given(
        new OrderDrafted($customerId, OrderOrigin::Checkout, Currency::of('GBP')),
        new OrderLineAdded($line),
        new OrderPlaced(new OrderTotals(Money::of('96.00', 'GBP'), []), $placedAt),
    )
    ->when(static fn (Order $order) => $order->addLine($anotherLine))
    ->thenFailsWith(DomainException::class, 'lines are frozen once placed');
```

The second argument is matched as a substring of the exception message. Pass it whenever an aggregate
has more than one guard throwing the same exception class, which is most of them. `Order`
refuses with `DomainException` from many different guards, so the class alone cannot tell you *which*
guard fired, and a test can pass because the wrong one did.

Put the message here rather than in a `try`/`catch` inside `when()`. A wrapper like that reports its
failure against the wrong expectation, and it asserts nothing at all if the interaction unexpectedly
succeeds.

#### Creating commands

`whenCreating()` runs a static factory, which produces the aggregate rather than receiving one:

```php
AggregateScenario::for(Order::class, OrderId::fromString('order-1'))
    ->whenCreating(static fn (): Order => Order::draft($command))
    ->then(new OrderDrafted($customerId, OrderOrigin::Checkout, Currency::of('GBP')))
    ->andState(static fn (Order $order) => self::assertSame(OrderState::Drafted, $order->state()));
```

`given()` before it is rejected, because a creating command has no prior stream.

One limit: when a factory refuses, it throws instead of returning, so `thenFailsWith()` can check the
exception but cannot check that nothing was recorded. It skips that half rather than passing it
vacuously.

#### Asserting without a command

`thenState()` asserts how `given()` folds, with no command at all:

```php
->given(new AllocationOpened($orderId, Money::of('50.00', 'GBP'), []))
->thenState(static fn (Allocation $a) => self::assertTrue($a->order()->equals($orderId)));
```

`thenReplayFailsWith()` asserts the opposite: that the history itself is rejected during replay. For
example, the ledger refuses a history that opens one account code with two different account types.

#### Reaching the recorded events

`andReleased()` hands you the recorded events when one of them is the *input* to something else you are
testing, such as a ledger transaction factory. Chain it after `then()`, so the list is proven first:

```php
->then($expectedCapture)
->andReleased(static function (array $released) use ($txnId, $paymentId): void {
    self::assertInstanceOf(PaymentCaptured::class, $released[0]);

    $charge = PaymentTransactionFactory::fromCaptured($released[0], $txnId, $paymentId);

    self::assertInstanceOf(Charge::class, $charge->type);
});
```

#### Two habits worth keeping

**`given()` accumulates across calls**, so a shared bundle of prior events composes with one more:

```php
->given(...self::placedOrder())->given($extraFact)
```

**Anchor each shared bundle of prior events to the real command.** A hand-built `given()` stream can
drift from what the command actually records, and every scenario built on it keeps passing against a
fiction. One `whenCreating(...)->then(...self::placedOrder())` test per bundle turns that drift into a
single failing test.

### The direct style

Use plain PHPUnit instead of the DSL when:

- **the outcome is a returned value.** `when()` discards what the interaction returns, so if the
  `Result` *is* the point of the test, call the method directly.
- **the test is a multi-step story** with assertions between the steps.
- **the subject is persistence.** The DSL never touches a message store.

```php
$order = Order::draft(new DraftOrder(
    OrderId::fromString('order-1'),
    CustomerId::fromString('cus-1'),
    OrderOrigin::Checkout,
    Currency::of('GBP'),
));

$order->addLine($line);
$order->place(Instant::of(1_767_225_600));

self::assertSame(OrderState::Placed, $order->state());
self::assertTrue(Money::of('96.00', 'GBP')->isEqualTo($order->amountDue()->expect('placed')));
```

For operations that return a `Result`, assert on the value rather than catching anything. Note that
`Result::match()` takes the **error** callback first; named arguments keep that readable:

```php
$balance->applyToOrder($orderId, Money::of('100.00', 'GBP'))->match(
    err: static fn (BalanceRejection $rejection) => self::assertSame(
        BalanceRejectionReason::InsufficientBalance,
        $rejection->reason,
    ),
    ok: static fn () => self::fail('Applying more than the available balance must be rejected.'),
);
```

A round trip through a repository proves the aggregate rebuilds to the same state from its events:

```php
$repository = new EventSourcedAggregateRootRepository(Order::class, new InMemoryMessageRepository());

$repository->persist($order);

self::assertSame(OrderState::Placed, $repository->retrieve($orderId)->state());
```

---

## Testing a process manager

Sagas are the easiest part of the package to test, because `handle()` is a pure function of the message,
the saga's state and the facts you pass in. No store, no bus, no database.
[examples/04-a-saga-decides.php](../examples/04-a-saga-decides.php) is a runnable version of this
section.

Build messages with the headers a saga reads, key the state the way a runner would, and call
`handle()`:

```php
use Brick\DateTime\Duration;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Ordering\OrderTotals;
use JoelButcher\Billing\Contracts\Process\AvailableBalance;
use JoelButcher\Billing\Contracts\Process\FactRequest;
use JoelButcher\Billing\Contracts\Process\ProcessFacts;
use JoelButcher\Billing\Contracts\Process\ProcessInput;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Core\Ordering\Event\OrderPlaced;
use JoelButcher\Billing\Core\Process\MessageCorrelation;
use JoelButcher\Billing\Core\Process\OrderSettlementProcess;
use JoelButcher\Billing\Core\Shared\Instants;

$placedAt = Instant::of(1_767_225_600);

$message = new Message(
    new OrderPlaced(new OrderTotals(Money::of('60.00', 'GBP'), []), $placedAt),
    [
        Header::EVENT_ID               => 'evt-0001',
        Header::AGGREGATE_ROOT_ID      => $orderId,
        MessageHeaders::TENANT_ID      => TenantId::single()->toString(),
        MessageHeaders::CORRELATION_ID => 'checkout-1',
    ],
)->withTimeOfRecording(Instants::toNative($placedAt));

$key = MessageCorrelation::keyFor(OrderSettlementProcess::type(), $message)->withScope($orderId->value);

$process = new OrderSettlementProcess(Duration::ofDays(7));

// At placement the saga asks how much stored credit the order can draw on. Answer it:
// an explicit zero means "none", while no answer means "ask again later".
$facts = $process->requires($message)->mapOrElse(
    static fn (): ProcessFacts => ProcessFacts::none(),
    static fn (FactRequest $request): ProcessFacts => ProcessFacts::forBalances(
        $request,
        new AvailableBalance($orderId, CustomerBalanceId::fromString('bal-1'), Money::zero('GBP')),
    ),
);

$process->handle(new ProcessInput($key, $message, $facts));
$reaction = $process->reaction();
```

Then assert on the reaction. The per-kind accessors read well:

```php
self::assertCount(1, $reaction->commands());    // SetPaymentDeadline on the order
self::assertCount(1, $reaction->deadlines());   // the payment deadline, seven days out
```

Use `effects()` when the order of effects is what you are pinning:

```php
$effects = $reaction->effects();

self::assertInstanceOf(AddressedCommand::class, $effects->at(0)->effect);
self::assertInstanceOf(ScheduleDeadline::class, $effects->at(1)->effect);
```

Three behaviours deserve a test each.

**Redelivery changes nothing.** Handle the same message twice; the second reaction must be empty.

```php
$process->handle($input);
$process->handle($input);

self::assertTrue($process->reaction()->isEmpty(), 'A redelivered message must change nothing.');
```

**Keys are deterministic.** A fresh instance handling the same messages must produce identical
`EffectKey`s. That is what lets your outbox recognise work it has already committed.

```php
$keysOf = static fn (ProcessReaction $reaction): array => $reaction->effects()
    ->map(static fn (ProcessEffect $effect): string => $effect->key->value)
    ->toArray();

$first = new OrderSettlementProcess(Duration::ofDays(7));
$first->handle($input);

$second = new OrderSettlementProcess(Duration::ofDays(7));
$second->handle($input);

self::assertSame($keysOf($first->reaction()), $keysOf($second->reaction()));
```

**Mismatched facts move no money.** Hand the saga facts that answer a *different* question and assert
it commands nothing:

```php
$facts = ProcessFacts::forRequest(
    FactRequest::outstanding($someOtherOrderId),   // not what the saga asked for
    $target,
);

$process->handle(new ProcessInput($key, $captureMessage, $facts));

self::assertSame([], $process->reaction()->commands(), 'Mismatched facts must move no money.');
```

Your own sagas are tested the same way.

---

## Testing your adapter

The package's own suite covers the domain. What needs your tests is everything at the edge: the ports you
implement and the loop that runs the sagas. Each test below targets a mistake that passes every happy-path
test and fails in production.

### The idempotency guard

```php
public function test_only_one_claim_wins(): void
{
    $key = IdempotencyKey::fromString('acme:evt_1');

    self::assertTrue($this->guard->claim($key));
    self::assertFalse($this->guard->claim($key));
}
```

Then prove it under real concurrency: two connections, one key. A check-then-insert implementation
passes the test above and fails this one.

### The process state store

The design rests on its compare-and-set behaviour, and a store that silently overwrites passes every
single-threaded test you can write. Run the first two against `InMemoryProcessStateStore` as well as
your own store to check they agree. The last two need things only a real store has: a way to inject a
failure mid-commit, and a serialization round trip.

```php
public function test_a_stale_expected_version_loses(): void
{
    $this->store->save($key, $process, ProcessStateStore::NEW_PROCESS, $reaction);

    // A second writer that also read "no process yet" must lose.
    $this->store->save($key, $otherProcess, ProcessStateStore::NEW_PROCESS, $otherReaction)->match(
        err: static fn (ConcurrentProcessModification $clash) => self::assertSame(0, $clash->expectedVersion),
        ok: static fn () => self::fail('A stale write must be refused.'),
    );
}

public function test_committing_the_same_reaction_twice_does_not_duplicate_effects(): void
{
    $this->store->save($key, $process, 0, $reaction);
    $this->store->save($key, $process, 1, $reaction);   // same EffectKeys

    self::assertSame(
        $reaction->effects()->count(),
        $this->countStoredEffects($key),
        'Effects must be keyed on EffectKey, never appended twice.',
    );
}

public function test_state_and_effects_commit_together(): void
{
    // Force a failure after the state write and assert that neither landed.
}

public function test_state_survives_a_round_trip(): void
{
    // Save a saga mid-flow, load it, and assert ->state() equals what was saved, field for field.
}
```

### The agency placement store

Two reversals of one agency placement handled at once each pass the placement's own check, since
each read it before the other wrote. Only your message repository refusing a stale version stops the
second. Extend the shipped contract with the repository your placements persist through:

```php
use EventSauce\EventSourcing\MessageRepository;
use JoelButcher\Billing\Testing\Contract\AgencyPlacementStoreTestCase;

final class PlacementStoreTest extends AgencyPlacementStoreTestCase
{
    protected function messageRepository(): MessageRepository
    {
        return $this->freshDatabaseMessageRepository();   // your real store, emptied
    }
}
```

It books a placement, reverses it in full from two reads taken at the same version, and fails unless
the second persist throws and leaves only one reversal behind. A repository that appends regardless,
such as EventSauce's `InMemoryMessageRepository`, fails it.

### The effect applier

Apply one reaction twice and assert each side effect happened once:

```php
public function test_applying_a_reaction_twice_is_idempotent(): void
{
    $this->applier->apply($reaction);
    $this->applier->apply($reaction);

    self::assertCount(1, $this->commandBus->dispatched());
}
```

### Causation

The easiest thing to leave out and the hardest to diagnose. Assert that the events produced by a caused
command carry the header:

```php
public function test_a_caused_command_stamps_causation_on_the_events_it_produces(): void
{
    $this->applier->apply($reactionWithCausedCommand);

    self::assertSame(
        'expected-causation',
        $this->messages->last()->header(MessageHeaders::CAUSATION_ID),
        'Without this the saga never accepts the fact and stalls.',
    );
}
```

### Saga registration

A saga missing from your factory never advances, and nothing tells you. Pin the list:

```php
public function test_every_saga_we_rely_on_is_registered(): void
{
    $expected = [
        OrderSettlementProcess::class,
        AuthCaptureProcess::class,
        DirectDebitCollectionProcess::class,
        ChargebackProcess::class,
        RefundProcess::class,
        LenderAdvanceProcess::class,
        LenderAdvanceReturnProcess::class,
        SettlementReconciliationProcess::class,
    ];

    self::assertSame([], array_diff($expected, $this->sagas->classes()));
}
```

`$this->sagas` is the factory from [integration.md § Building the sagas](integration.md#building-the-sagas).

### Obligation target ordering

Getting this wrong does not fail. It funds the wrong order first on a multi-order lender advance.

```php
public function test_targets_come_back_in_the_order_asked(): void
{
    $targets = $this->resolver->outstanding($second, $first, $third);

    self::assertSame(
        [$second->value, $first->value, $third->value],
        array_map(static fn (ObligationTarget $t): string => $t->order->value, $targets),
    );
}
```

### Message headers

Persist an aggregate through your real repository wiring and assert the dispatched message carries an
event id, a time of recording, `tenant_id` and `correlation_id`. A missing event id is the classic gap:
EventSauce's `DefaultHeadersDecorator` does not add one, so `EventIdMessageDecorator` must be in the
chain (see [integration.md § The decorator chain](integration.md#the-decorator-chain)).

### Gateway adapters

Assert the four rules from [integration.md § Gateway adapters](integration.md#gateway-adapters): a
provider failure becomes `Err(GatewayError)` rather than an exception, `retryable` is set honestly, the
idempotency key reaches the provider, and the returned `GatewayAck` carries the provider's own reference.
