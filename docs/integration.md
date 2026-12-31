# Integration

Everything your application has to supply before the core can run in production, and what the core
expects from each piece. This page is framework-neutral. For Laravel-specific wiring, see
[laravel.md](laravel.md).

If you have not yet run anything, start with [getting-started.md](getting-started.md), and read
[concepts.md](concepts.md) for the rules this page assumes. [examples/05-process-runner.php](../examples/05-process-runner.php)
is a runnable, in-memory version of most of what follows.

- [Overview](#overview)
- [Ports at a glance](#ports-at-a-glance)
- [Aggregate repositories](#aggregate-repositories)
- [The simple ports](#the-simple-ports): a PSR-20 clock, `IdGenerator`, `IdempotencyGuard`
- [DeadlineScheduler](#deadlinescheduler)
- [Building the sagas](#building-the-sagas)
- [ProcessStateStore](#processstatestore)
- [The process runner](#the-process-runner)
- [Resolving facts](#resolving-facts)
- [Applying effects](#applying-effects)
- [Opening allocations](#opening-allocations)
- [Driving an order's paid state](#driving-an-orders-paid-state)
- [The handlers the sagas rely on](#the-handlers-the-sagas-rely-on)
- [Taking a payment](#taking-a-payment)
- [Gateway adapters](#gateway-adapters)
- [Translating webhooks](#translating-webhooks)
- [Card and bank details stay with the provider](#card-and-bank-details-stay-with-the-provider)
- [Lenders](#lenders)
- [Ledger configuration](#ledger-configuration)
- [Projections](#projections)
- [From in-memory to durable](#from-in-memory-to-durable)
- [When something keeps failing](#when-something-keeps-failing)
- [Troubleshooting](#troubleshooting)
- [Integration checklist](#integration-checklist)

---

## Overview

The core makes decisions. Your application makes those decisions durable and visible:

```
       your HTTP / CLI / queue layer
                    │
                    ▼
       ┌────────────────────────────┐
       │  command handlers          │  turn a request into an aggregate call
       └────────────┬───────────────┘
                    ▼
       ┌────────────────────────────┐
       │  aggregate repositories    │  EventSauce, over your MessageRepository
       └────────────┬───────────────┘
                    │ recorded messages
                    ▼
       ┌────────────────────────────┐
       │  the process runner        │  you write this loop
       │   1. correlate + route     │
       │   2. load state            │
       │   3. resolve facts         │
       │   4. handle                │
       │   5. save state + effects  │  in ONE transaction
       └────────────┬───────────────┘
                    ▼
       ┌────────────────────────────┐
       │  effect applier            │  drains the outbox: commands, deadlines, notifications
       └────────────────────────────┘
                    │
       gateway adapters, schedulers, your event bus
```

Four jobs belong to you and cannot move into the core:

1. **Resolve read-side facts before a saga handles a message.** Doing the query outside the handler is
   what keeps replay deterministic.
2. **Commit saga state and its effects in one transaction**, then apply the effects from that record
   (a transactional outbox).
3. **Stamp causation** onto every event produced by applying a caused command.
4. **Deliver deadline firings back to the saga** that scheduled them, never straight to an aggregate.
5. **Open an allocation for every placed order, and drive the order's state** (paid, partially paid,
   refunded) from allocation facts and saga notifications. No saga does either; see
   [The handlers the sagas rely on](#the-handlers-the-sagas-rely-on).

---

## Ports at a glance

The second column says what stops working without the port. The third says what the package ships:
test doubles live under `JoelButcher\Billing\Testing`, while the ledger implementations live in
`Core\Ledger` and are meant for production. Port names are relative to `JoelButcher\Billing\Contracts`.

| Port | Needed for | Shipped |
|---|---|---|
| Eight aggregate repositories (`OrderRepository`, `PaymentRepository`, …) | Everything | EventSauce's `InMemoryMessageRepository` behind `EventSourcedAggregateRootRepository` |
| `Psr\Clock\ClockInterface` (PSR-20) | Everything that timestamps | `InMemory\FrozenClock` |
| `Ports\IdGenerator` | Minting ids | `InMemory\SequentialIdGenerator` |
| `Ports\IdempotencyGuard` | Webhooks and retried client commands | `InMemory\InMemoryIdempotencyGuard` |
| `Ports\DeadlineScheduler` | Running sagas | `InMemory\InMemoryDeadlineScheduler` |
| `Process\ProcessStateStore` | Running sagas | `InMemory\InMemoryProcessStateStore` |
| `Process\ObligationTargetResolver` | Running sagas (outstanding and per-source facts) | None shipped. Answer it from a projection |
| Available-balance facts (no port) | `OrderSettlementProcess` (it asks at every placement) | None. Build `AvailableBalance` values from your balance projection |
| `Ports\Gateway\GatewayRegistry` | Payments and refunds | `Fakes\Gateway\SimpleGatewayRegistry` |
| One adapter per gateway capability (`SupportsInstantCharge`, …) | Payments and refunds | `Fakes\Gateway\Fake*Gateway` |
| `Ports\Gateway\GatewayEventTranslator` | Turning webhooks into commands | None |
| `Ledger\ChartOfAccounts` | The ledger | `DefaultChartOfAccounts`, `AgencyChartOfAccounts`, `SegregatedAgencyChartOfAccounts` (all production-ready) |
| `Ledger\PostingPolicy` | The ledger | `DefaultPostingPolicy`, wrapped by the `PostingPolicies` registry |
| `Ledger\PlacementPolicy` | The ledger | `DefaultPlacementPolicy`, `DeferredRevenuePlacementPolicy` |
| `Ledger\PayoutBankRouting` | Optional: payouts to more than one bank account | `SingleBank` (the default), `BankPerCurrency` |

A few more pieces have no interface in this package but are still yours: an EventSauce
`MessageRepository` for the event store, a message serializer, and a decorator that stamps
`correlation_id`. The package ships the decorators for the event id, the tenant and the causation id
(see [The decorator chain](#the-decorator-chain)). [From in-memory to durable](#from-in-memory-to-durable)
covers choosing the event store and delivering its events reliably.

---

## Aggregate repositories

There is one repository per context. Each contract is a narrowed EventSauce `AggregateRootRepository`
with no query methods (reads come from projections):

```php
interface OrderRepository extends AggregateRootRepository {}
```

| Contract | Aggregate root to build it with |
|---|---|
| `Contracts\Ordering\OrderRepository` | `Infra\Ordering\Order` |
| `Contracts\Payments\PaymentRepository` | `Infra\Payments\Payment` |
| `Contracts\Refunds\RefundRepository` | `Infra\Refunds\Refund` |
| `Contracts\Allocation\AllocationRepository` | `Infra\Allocation\Allocation` |
| `Contracts\CustomerBalance\CustomerBalanceRepository` | `Infra\CustomerBalance\CustomerBalance` |
| `Contracts\Ledger\LedgerRepository` | `Infra\Ledger\Ledger` |
| `Contracts\Financing\LenderAdvanceRepository` | `Infra\Financing\LenderAdvance` |
| `Contracts\Financing\LenderStatementRepository` | `Infra\Financing\LenderStatement` |
| `Contracts\Settlement\SettlementRepository` | `Infra\Settlement\Settlement` |

An agent collecting money for a principal adds two more, both in the Ledger context:

| Contract | Aggregate root to build it with |
|---|---|
| `Contracts\Ledger\AgencyPlacementRepository` | `Infra\Ledger\AgencyPlacement` |
| `Contracts\Ledger\PrincipalTermsRepository` | `Infra\Ledger\PrincipalTerms` |

EventSauce's `EventSourcedAggregateRootRepository` is not final, so the shortest implementation extends
it:

```php
use EventSauce\EventSourcing\ClassNameInflector;
use EventSauce\EventSourcing\EventSourcedAggregateRootRepository;
use EventSauce\EventSourcing\MessageDecorator;
use EventSauce\EventSourcing\MessageDispatcher;
use EventSauce\EventSourcing\MessageRepository;
use JoelButcher\Billing\Contracts\Ordering\OrderRepository;
use JoelButcher\Billing\Infra\Ordering\Order;

/** @extends EventSourcedAggregateRootRepository<Order> */
final class EventStoreOrderRepository extends EventSourcedAggregateRootRepository implements OrderRepository
{
    public function __construct(
        MessageRepository $messages,
        MessageDispatcher $dispatcher,
        MessageDecorator $decorator,
        ClassNameInflector $inflector,
    ) {
        parent::__construct(Order::class, $messages, $dispatcher, $decorator, $inflector);
    }
}
```

All four arguments must be the same for every repository: one message store, one dispatcher (so every
event reaches your runner and projections), one decorator chain (so every event carries the same
headers) and one class-name inflector (next section).

The inflector matters here because EventSauce writes the aggregate type into every message's
`__aggregate_root_type` header. Left at its default, that name is derived from the PHP class, so moving
or renaming a class would change what new messages store.

### The class-name inflector

Three kinds of class name end up in stored messages:

- **events**, as the event type (`billing.order.placed`);
- **aggregate-root id types**, which a message serializer writes next to each id so it can rebuild it
  (`billing.order_id`);
- **aggregate roots**, which the repository writes as the aggregate type (`billing.order`).

Every one of those strings is permanent once stored, and the package ships all of them. Build the one
inflector that names them and use it everywhere a class is named: the repositories,
`DefaultHeadersDecorator` and your message serializer.

```php
use EventSauce\EventSourcing\Serialization\ConstructingMessageSerializer;
use JoelButcher\Billing\Infra\Shared\BillingClassNames;

$inflector = BillingClassNames::inflector();
$serializer = new ConstructingMessageSerializer($inflector);
```

`BillingClassNames::map()` is the array behind it: the nine per-context event maps
(`OrderingEventNames::MAP` and the rest; the Process context records no events), then
`Core\Shared\IdentifierNames::MAP` for the id types and `Infra\Shared\AggregateRootNames::MAP`
for the aggregate roots. Building it validates the whole catalogue and throws
`InvalidArgumentException` on a malformed event name, a class mapped twice or a name claimed twice, so a
broken map fails at boot rather than in stored data. Every name is listed in
[reference/event-names.md](reference/event-names.md) and [reference/class-names.md](reference/class-names.md).

If your own classes go through the same serializer, merge them in with `ClassNameMaps::merge()`, which
refuses a name the package already uses:

```php
use EventSauce\EventSourcing\ExplicitlyMappedClassNameInflector;
use JoelButcher\Billing\Core\Shared\ClassNameMaps;

$inflector = new ExplicitlyMappedClassNameInflector(ClassNameMaps::merge(
    BillingClassNames::map(),
    [SubscriptionStarted::class => 'subscription.started'],
));
```

An inflector built from the event maps alone (`EventNames::merge(...)`) names events correctly, but it
cannot name an id or an aggregate root, so a serializer or repository given it throws
`UnableToInflectClassName` on the first message. Use `BillingClassNames::inflector()` wherever messages
are stored. [examples/support/InMemoryBilling.php](../examples/support/InMemoryBilling.php) does.

### The decorator chain

Sagas and the runner rely on these headers. Make sure each is stamped before a message reaches the
runner:

| Header | Stamped by |
|---|---|
| `Header::TIME_OF_RECORDING` | EventSauce's `DefaultHeadersDecorator` |
| `Header::AGGREGATE_ROOT_VERSION` | EventSauce's `EventSourcedAggregateRootRepository`. Keep it when you store and relay messages: `OrderSettlementProcess` orders your suspensions and resumes by it, and throws without it |
| `Header::EVENT_ID` | `Infra\Shared\EventIdMessageDecorator`. EventSauce's `DefaultHeadersDecorator` does not set it |
| `MessageHeaders::TENANT_ID` (`tenant_id`) | `Infra\Shared\TenantMessageDecorator` |
| `MessageHeaders::CORRELATION_ID` (`correlation_id`) | **You.** Nothing in the core stamps it |
| `MessageHeaders::CAUSATION_ID` (`causation_id`) | `Infra\Shared\CausationMessageDecorator`, while a caused command is applied |

```php
use EventSauce\EventSourcing\DefaultHeadersDecorator;
use EventSauce\EventSourcing\MessageDecoratorChain;
use JoelButcher\Billing\Infra\Shared\CausationContext;
use JoelButcher\Billing\Infra\Shared\CausationMessageDecorator;
use JoelButcher\Billing\Infra\Shared\EventIdMessageDecorator;
use JoelButcher\Billing\Infra\Shared\TenantMessageDecorator;

$causation = new CausationContext();   // one shared instance; the effect applier uses it too

$decorator = new MessageDecoratorChain(
    new DefaultHeadersDecorator(inflector: $inflector),   // time of recording, event type
    new EventIdMessageDecorator($ids),                    // event id, from your IdGenerator
    new TenantMessageDecorator($tenantId),                // tenant_id
    new CausationMessageDecorator($causation),            // causation_id
    new CorrelationDecorator($correlation),               // yours: correlation_id (and actor, provider)
);
```

Some EventSauce message repositories add an event id when they write a row, but that only changes
the stored copy. The message the repository dispatches to your runner is the one your decorators
produced, so the id is stamped in the chain. `EventIdMessageDecorator` stamps your `IdGenerator`'s next
ULID and leaves a message that already carries an id alone.

The correlation decorator is yours to write, because only your application knows which workflow a
message belongs to. Seed a correlation id once per unit of work (a request, a job, a webhook) and stamp
it on every message recorded inside it. Every saga correlates on
it, so a message without one cannot be routed: `MessageCorrelation::keyFor()` throws a
`LogicException` that names the missing header.

`TenantMessageDecorator` throws if a message already carries a *different* tenant. Single-tenant
applications pass `TenantId::single()`.

---

## The simple ports

### Clock (PSR-20)

The core has no clock port of its own. It asks for PSR-20's `Psr\Clock\ClockInterface`, the same
interface EventSauce's `DefaultHeadersDecorator` takes for the time of recording:

```php
interface ClockInterface
{
    public function now(): DateTimeImmutable;
}
```

Read the current time as an `Instant` with `Core\Shared\Instants::now($clock)`, rather than converting
the `DateTimeImmutable` by hand. The conversion gives the same instant whatever the native time's
timezone, and keeps microsecond precision.

Inject one implementation everywhere, and give the same instance to `DefaultHeadersDecorator`, so the
time of recording and your commands' timestamps agree. In Laravel, bind a clock that
returns `Date::now()->toImmutable()`, so `travelTo()` moves it in tests and `Date::use()` configuration
applies. Command
handlers should never call `Instant::now()` directly, or a `FrozenClock` cannot control them in tests.
Time-zone rendering belongs in projections.

### IdGenerator

```php
interface IdGenerator
{
    public function ulid(): string;   // a raw string; wrap it in a typed id
}
```

Ids must sort in creation order, which is why the port asks for a ULID.

#### Choosing ids

Mint a fresh ULID for things a person starts: an order, a payment, a refund. For things your handlers
create *in reaction to* an event, derive the id from that event instead, so a handler that runs twice
addresses the same stream or record rather than creating a second one:

| What | A deterministic choice | Why it matters |
|---|---|---|
| An order's allocation | `alloc-{orderId}` | Your `ObligationTargetResolver` must find it from the order id |
| A ledger `TransactionId` | derived from the source event, e.g. `txn-{eventId}` | A redelivered `billing.payment.captured` must not post twice |
| A `JournalSource` for an entry | `JournalSource::fromEvent('billing.order.placed:{orderId}')` | The ledger refuses a source it has already recorded |
| A ledger | one per legal entity (or per tenant), e.g. `ledger-main` | It holds every currency; entries balance per currency |

The ledger refuses a second entry for the same `JournalSource`, so deterministic sources turn a
duplicate post into a loud error rather than doubled books. See
[guides/ledger.md](guides/ledger.md#opening-a-ledger-and-posting).

### IdempotencyGuard

```php
interface IdempotencyGuard
{
    public function claim(IdempotencyKey $key): bool;   // true = you won, go ahead
}
```

The claim must be **atomic**, so two workers can never both win. An insert against a unique
constraint is the usual implementation. Check-then-insert is not atomic and will eventually process a
webhook twice.

Claim before acting in two places: when translating a gateway event (keyed by the provider's event id)
and when handling a client command that may be retried (keyed by the caller's idempotency key).

```php
if (! $guard->claim(IdempotencyKey::fromString("acme:{$event->eventId}"))) {
    return;   // already handled
}
```

Claimed keys are never released.

---

## DeadlineScheduler

```php
interface DeadlineScheduler
{
    public function schedule(DeadlineId $id, Instant $at, object $command): void;
    public function cancel(DeadlineId $id): void;
}
```

The core owns no timers. A saga asks for one, and you deliver `$command` back when `$at` arrives. Your
scheduler must be:

- **Durable.** An authorization window can last days and has to survive a deploy.
- **Cancellable by id.** Cancelling an unknown or already-fired id does nothing; it is not an error.
- **Re-armable.** Scheduling an id that already exists replaces it.
- **Aimed at the saga.** The command is a `Contracts\Process\DeadlineFired`. The saga compares its
  deadline id with the one it currently holds, so a stale or duplicate firing changes nothing. Routing
  the firing straight to an aggregate skips that check and can expire an order that was paid a second
  earlier.

To deliver a firing, wrap it in a message addressed to the process that asked for it. A
`ScheduleDeadline` carries that process's `ProcessStateKey` in `$process`, so store it alongside the
timer and build the headers from it when the timer fires:

```php
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;

$message = new Message($firing, [                       // $firing: the stored DeadlineFired
    Header::EVENT_ID               => $firing->deadline->toString(),   // stable across redelivery
    MessageHeaders::TENANT_ID      => $process->tenant->toString(),
    MessageHeaders::CORRELATION_ID => $process->correlation->toString(),
]);

$runner->handle($message->withTimeOfRecording($clock->now()));
```

Every shipped saga routes a `DeadlineFired` by correlation alone (to the workflow's single instance, or
to every instance in it) and checks the deadline id itself, so the firing does not need a scope.

---

## Building the sagas

Five of the nine shipped sagas take a `Brick\DateTime\Duration` as their first constructor argument, and
every saga takes its saved state as its last (optional) argument:

| Saga | `ProcessType` | Constructor |
|---|---|---|
| `OrderSettlementProcess` | `order_settlement` | `(Duration $paymentWindow, ?OrderSettlementState $state = null)` |
| `AuthCaptureProcess` | `auth_capture` | `(Duration $authorizationWindow, ?PaymentCollectionState $state = null)` |
| `DirectDebitCollectionProcess` | `direct_debit_collection` | `(Duration $confirmationWindow, ?PaymentCollectionState $state = null)` |
| `ChargebackProcess` | `chargeback` | `(Duration $evidenceWindow, ?PaymentCompensationState $state = null)` |
| `RefundProcess` | `refund_coordination` | `(Duration $gatewayWindow, ?RefundCoordinationState $state = null)` |
| `LenderAdvanceProcess` | `lender_advance` | `(?LenderAdvanceState $state = null)` |
| `LenderAdvanceReturnProcess` | `lender_advance_return` | `(?LenderAdvanceReturnState $state = null)` |
| `SettlementReconciliationProcess` | `settlement_reconciliation` | `(?SettlementReconciliationState $state = null)` |
| `PrepaymentChargebackProcess` | `prepayment_chargeback` | `(?PrepaymentChargebackState $state = null)` |

The sagas live in `Core\Process` and the state classes in `Contracts\Process`. Because of the windows,
neither a runner nor a state store can build a saga with `new $class()`. Put that knowledge in one
place, a saga factory keyed by `ProcessType`, and hand it to both. It answers three questions: which
sagas are registered, how to build one fresh, and how to rebuild one around saved state. Which state
value to save needs no factory: every `ProcessManager` returns it from `state()`.

```php
use Brick\DateTime\Duration;
use JoelButcher\Billing\Contracts\Process\ProcessManager;
use JoelButcher\Billing\Contracts\Process\ProcessType;

final readonly class SagaDefinition
{
    /**
     * @param class-string<ProcessManager>     $class
     * @param Closure(?object): ProcessManager $build fresh from null, or rebuilt from saved state
     */
    public function __construct(
        public string $class,
        public Closure $build,
    ) {}
}

final readonly class SagaFactory
{
    /** @var array<string, SagaDefinition> keyed by ProcessType value */
    private array $definitions;

    public function __construct(SagaDefinition ...$definitions)
    {
        $keyed = [];

        foreach ($definitions as $definition) {
            $keyed[$definition->class::type()->value] = $definition;
        }

        $this->definitions = $keyed;
    }

    /** @return list<class-string<ProcessManager>> */
    public function classes(): array
    {
        return array_values(array_map(static fn (SagaDefinition $d): string => $d->class, $this->definitions));
    }

    public function fresh(ProcessType $type): ProcessManager
    {
        return ($this->definition($type)->build)(null);
    }

    public function restore(ProcessType $type, object $state): ProcessManager
    {
        return ($this->definition($type)->build)($state);
    }

    private function definition(ProcessType $type): SagaDefinition
    {
        return $this->definitions[$type->value]
            ?? throw new LogicException("No saga is registered for process type \"{$type->value}\".");
    }
}
```

Then register every saga you run, with the windows your application chose:

```php
$sagas = new SagaFactory(
    new SagaDefinition(
        OrderSettlementProcess::class,
        static fn (?object $s) => new OrderSettlementProcess(Duration::ofDays(7), $s),
    ),
    new SagaDefinition(
        AuthCaptureProcess::class,
        static fn (?object $s) => new AuthCaptureProcess(Duration::ofDays(7), $s),
    ),
    new SagaDefinition(
        DirectDebitCollectionProcess::class,
        static fn (?object $s) => new DirectDebitCollectionProcess(Duration::ofDays(5), $s),
    ),
    new SagaDefinition(
        ChargebackProcess::class,
        static fn (?object $s) => new ChargebackProcess(Duration::ofDays(10), $s),
    ),
    new SagaDefinition(
        RefundProcess::class,
        static fn (?object $s) => new RefundProcess(Duration::ofDays(5), $s),
    ),
    new SagaDefinition(
        LenderAdvanceProcess::class,
        static fn (?object $s) => new LenderAdvanceProcess($s),
    ),
    new SagaDefinition(
        LenderAdvanceReturnProcess::class,
        static fn (?object $s) => new LenderAdvanceReturnProcess($s),
    ),
    new SagaDefinition(
        SettlementReconciliationProcess::class,
        static fn (?object $s) => new SettlementReconciliationProcess($s),
    ),
    new SagaDefinition(
        PrepaymentChargebackProcess::class,
        static fn (?object $s) => new PrepaymentChargebackProcess($s),
    ),
    // ...and your own sagas
);
```

Each `build` closure passes the saved state straight to the constructor, so a state of the wrong class
fails loudly with a `TypeError` rather than silently starting a fresh saga, which would forget money
the saga had in flight.

[examples/support/SagaFactory.php](../examples/support/SagaFactory.php) is a runnable variant with a
different shape: a private constructor and a static `SagaFactory::shipped()` that takes the six windows
as arguments, fully typed so it passes PHPStan at level max. Either shape works; what matters is that
one object knows how to build and restore every saga you run.

The windows above are placeholders. Set each one from your provider or scheme: the authorization
window is your card provider's hold period, the confirmation window is how long your direct-debit
scheme takes to confirm, and so on. [guides/process-managers.md](guides/process-managers.md) explains
what each window controls.

This factory is also your saga registry. A saga that is not in it never advances, and nothing reports
the omission, so pin the list with a test (see [testing.md](testing.md#saga-registration)).

---

## ProcessStateStore

```php
interface ProcessStateStore
{
    public const int NEW_PROCESS = 0;

    /** @return Option<StoredProcess> */
    public function load(ProcessStateKey $key): Option;

    /** @return Result<SavedProcess, ConcurrentProcessModification> */
    public function save(
        ProcessStateKey $key,
        ProcessManager $process,
        int $expectedVersion,
        ProcessReaction $reaction,
    ): Result;
}
```

No production implementation ships. `Testing\InMemory\InMemoryProcessStateStore` keeps the whole
contract in arrays, for tests and as a reference to read. It is not durable. It saves each process's
`state()` and rebuilds the process on every load through the restore half of your saga factory, the same
round trip a database store makes:

```php
use JoelButcher\Billing\Testing\InMemory\InMemoryProcessStateStore;

$store = new InMemoryProcessStateStore($sagas->restore(...));
```

### Both halves of the contract are required

**1. Compare-and-set.** `load()` returns the version the state was read at. `save()` quotes that version
and returns `Err(ConcurrentProcessModification)` if another worker saved first. A process that does not
exist yet is saved at `NEW_PROCESS` (0). Losing that race is an expected outcome, which is why it is a
`Result` rather than an exception. The caller throws its decision away and handles the message again from
the state that won. It must never merge the two.

**2. State and effects in one write.** The new state and the reaction's effects are committed together,
then applied from that same record. Each effect carries an `EffectKey`, which is identical every time the
same message is handled, so commit effects keyed on it: committing a key that already exists must leave
the existing record alone and must not add a second copy. Together these make each step exactly-once in effect, even though delivery is
at-least-once. A crash at any point leaves the effects recorded and safe to apply again.

### Keys

`ProcessStateKey` partitions by process type, tenant, correlation and an optional scope:

```php
$key = new ProcessStateKey(
    OrderSettlementProcess::type(),
    TenantId::fromString('tenant-42'),
    CorrelationId::fromString('corr-abc'),
    'order-1',                    // scope: one instance among several, or null
);

$key->key();   // a length-prefixed string that cannot collide; use it as your primary key
```

Never key state on correlation alone. Without the tenant, one tenant's messages could advance another
tenant's process.

The contract has no method for "every instance under this correlation", but a runner needs one for
workflow-wide routing (see [Routing](#routing)). Add it to your store as a query over type, tenant and
correlation; the in-memory store and the runner below call it `scopesIn()`.

### Serializing state

Every process keeps everything it remembers in one state value, which `ProcessManager::state()` returns;
the shipped sagas' state classes live in `Contracts\Process`. A saga takes that value back through its
constructor. Persist it, not the saga object, and rebuild the saga through your saga factory:

```php
// save()
$row = [
    'process_type' => $process::type()->toString(),   // the discriminator, never the PHP class name
    'state'        => $mapper->toArray($process->state()),
];

// load()
$process = $sagas->restore(ProcessType::fromString($row['process_type']), $mapper->fromArray($row['state']));
```

The stored format is as permanent as an event payload, so choose deliberately:

- **A mapper per state class** (more code, survives refactoring), or
- **Structured serialization of the state object** (less code, but every property rename becomes a
  migration).

Persist every field. A field you drop is something the saga silently forgets after a restart. For
example, a `SettlementReconciliationState` saved without its opened report still deduplicates
discrepancies but can no longer date them, so it stops escalating. `ProcessType` values are permanent and
validated as `lower_snake_case` so they can serve as stable storage values; see
[stability.md](stability.md).

### A sketch

```php
public function save(
    ProcessStateKey $key,
    ProcessManager $process,
    int $expectedVersion,
    ProcessReaction $reaction,
): Result {
    return $this->transaction(function () use ($key, $process, $expectedVersion, $reaction): Result {
        $written = $expectedVersion === self::NEW_PROCESS
            ? $this->insertIfAbsent($key, $process)                         // a concurrent creator must lose
            : $this->updateWhereVersionIs($key, $process, $expectedVersion); // the compare-and-set

        if (! $written) {
            return Err(new ConcurrentProcessModification($key, $expectedVersion, $this->currentVersion($key)));
        }

        foreach ($reaction->effects() as $ordinal => $effect) {
            $this->insertEffectIfAbsent($key, $effect->key, $ordinal, $effect->effect);   // keyed on EffectKey
        }

        return Ok(new SavedProcess($key, $expectedVersion + 1));
    });
}
```

`SavedProcess::$version` is returned rather than assumed, so a runner handling several messages for one
process can chain them without reading again.

---

## The process runner

You write this loop. The shape below is the one
[examples/support/ProcessRunner.php](../examples/support/ProcessRunner.php) runs against
`InMemoryProcessStateStore`. Registered as an EventSauce `MessageConsumer` on your dispatcher, it sees every recorded event:

```php
use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageConsumer;
use JoelButcher\Billing\Contracts\Process\ConcurrentProcessModification;
use JoelButcher\Billing\Contracts\Process\FactRequest;
use JoelButcher\Billing\Contracts\Process\ProcessFacts;
use JoelButcher\Billing\Contracts\Process\ProcessInput;
use JoelButcher\Billing\Contracts\Process\ProcessManager;
use JoelButcher\Billing\Contracts\Process\ProcessStateKey;
use JoelButcher\Billing\Contracts\Process\ProcessStateStore;
use JoelButcher\Billing\Contracts\Process\SavedProcess;
use JoelButcher\Billing\Contracts\Process\StoredProcess;

final class ProcessRunner implements MessageConsumer
{
    public function __construct(
        private readonly SagaFactory $sagas,
        private readonly ProcessStateStore $store,   // plus scopesIn(), see "Keys"
        private readonly FactResolver $facts,        // yours: see "Resolving facts"
        private readonly EffectApplier $effects,     // yours: see "Applying effects"
        private readonly int $maxAttempts = 3,
    ) {}

    public function handle(Message $message): void
    {
        foreach ($this->sagas->classes() as $class) {
            // Correlate: does this saga listen to this event, and on which header?
            $header = $class::correlateBy()[$message->payload()::class] ?? null;

            if ($header === null) {
                continue;
            }

            foreach ($this->keysFor($class, $message, $header) as $key) {
                $this->run($key, $message, 1);
            }
        }
    }

    private function run(ProcessStateKey $key, Message $message, int $attempt): void
    {
        // Load, or start fresh through the factory so a windowed saga gets its window.
        $stored = $this->store->load($key);
        $process = $stored->mapOrElse(
            fn (): ProcessManager => $this->sagas->fresh($key->type),
            static fn (StoredProcess $saved): ProcessManager => $saved->process,
        );
        $version = $stored->mapOrElse(
            static fn (): int => ProcessStateStore::NEW_PROCESS,
            static fn (StoredProcess $saved): int => $saved->version,
        );

        // A completed saga is finished for good; nothing may revive it. That holds only because
        // the store keeps its state: forget it, and a redelivered starting message builds a fresh
        // saga that starts the flow again. An order's settlement completes when the order is
        // completed, refunded, expired or cancelled, not when it is paid.
        if ($process->isComplete()) {
            return;
        }

        // Resolve exactly the facts the saga asked for, before it handles anything.
        $facts = $process->requires($message)->mapOrElse(
            static fn (): ProcessFacts => ProcessFacts::none(),
            fn (FactRequest $request): ProcessFacts => $this->facts->resolve($request),
        );

        $process->handle(new ProcessInput($key, $message, $facts));
        $reaction = $process->reaction();

        // Save state and effects together, then apply. Losing the race means another worker
        // moved this saga first: throw this decision away and handle again from its state.
        $this->store->save($key, $process, $version, $reaction)->match(
            err: function (ConcurrentProcessModification $clash) use ($key, $message, $attempt): void {
                if ($attempt >= $this->maxAttempts) {
                    throw new LogicException($clash->message());   // an alarm, never a silent drop
                }

                $this->run($key, $message, $attempt + 1);
            },
            ok: fn (SavedProcess $saved) => $this->effects->apply($key, $reaction),
        );
    }
}
```

In production, "apply" usually means "leave the committed effects for an outbox relay to apply", since
the store has already written them in the same transaction as the state. The in-memory example applies
them straight away.

Note the argument order of `Result::match()` in `gosuperscript/monads`: the **error** callback comes
first. Named arguments, as above, make that hard to get wrong.

### Routing

`route()` returns one of four kinds, and each produces a different set of keys:

| `ProcessRouteKind` | Built by | Keys to run |
|---|---|---|
| `None` | `ProcessRoute::none()` | none: not this saga's business |
| `Unscoped` | `ProcessRoute::workflowItself()` | the single unscoped key for the correlation |
| `Scoped` | `ProcessRoute::scopes(...)` | one key per named scope, created if it does not exist |
| `Workflow` | `ProcessRoute::everyScopeInWorkflow()` | **every stored instance** under the correlation |

```php
use JoelButcher\Billing\Contracts\Process\ProcessRouteKind;
use JoelButcher\Billing\Core\Process\MessageCorrelation;

/** @return list<ProcessStateKey> */
private function keysFor(string $class, Message $message, string $header): array
{
    $route = $class::route($message);

    // Reads tenant_id and the correlation header, and throws a LogicException naming
    // whichever is missing rather than building a wrong key.
    $workflow = MessageCorrelation::keyFor($class::type(), $message, $header);

    return match ($route->kind) {
        ProcessRouteKind::None     => [],
        ProcessRouteKind::Unscoped => [$workflow],
        ProcessRouteKind::Scoped   => array_map($workflow->withScope(...), $route->scopes),
        ProcessRouteKind::Workflow => array_map($workflow->withScope(...), $this->store->scopesIn($workflow)),
    };
}
```

`Workflow` routing is for events that do not name the instance they concern, such as a payment capture
or an allocation reversal. You enumerate every stored instance and run each one, and each saga
checks against its own state whether the event is really its business. That check is what stops one
return's reversal from completing an unrelated return's process under the same correlation id.
`scopesIn()` here is the extra query on your store described above.

### After a lost race

On `Err(ConcurrentProcessModification)`, throw the reaction away and start again: reload, resolve facts
again and handle on the instance you just loaded. Never reuse the old process object, because it has
already folded the message into stale state. Cap the retries and treat running out as an alarm.

---

## Resolving facts

A saga never queries anything. Instead, `requires()` returns `Option<FactRequest>` describing what it
needs, and you answer before calling `handle()`. `None` means it needs nothing and you pass
`ProcessFacts::none()`.

| `FactKind` | Built by | Question | Answered with |
|---|---|---|---|
| `Outstanding` | `FactRequest::outstanding(...$orders)` | How much can each order still absorb? | `ProcessFacts::forRequest($request, ...$targets)` |
| `AllocatedBySource` | `FactRequest::allocatedBy($sourceKey, ...$orders)` | How much did *this* funding source allocate to each order? (the most a compensation may take back) | `ProcessFacts::forRequest($request, ...$targets)` |
| `AvailableBalance` | `FactRequest::availableBalance(...$orders)` | How much customer credit can each order draw on? | `ProcessFacts::forBalances($request, ...$balances)` |

The first two come from the `ObligationTargetResolver` port, which you implement over a projection:

```php
interface ObligationTargetResolver
{
    /** @return list<ObligationTarget> */
    public function outstanding(OrderId ...$orders): array;

    /** @return list<ObligationTarget> */
    public function allocatedBy(string $fundingSourceKey, OrderId ...$orders): array;
}
```

`$fundingSourceKey` is a `FundingSourceRef::key()`, for example `captured_payment:pay-123`.
`$request->fundingSource` carries it as an `Option`.

`AvailableBalance` has no port. Build `Contracts\Process\AvailableBalance` values
(`order`, `balance`, `available`, and `settlesShortfalls`) from your customer-balance projection.
`OrderSettlementProcess` asks this question for every order it sees placed, because it draws on stored
credit before anything else. A customer with no credit should get an explicit zero. Leaving the question
unanswered does not mean "nothing": the saga keeps the draw outstanding and asks again on its next
message. Set `settlesShortfalls` from the balance's `billing.balance.shortfall_settlement_enabled` and
`billing.balance.shortfall_settlement_disabled` facts; it defaults to `false`, and only when it is `true` does
the saga record a claim for what the balance cannot cover (see
[Settling shortfalls from new credit](#settling-shortfalls-from-new-credit)).

A minimal resolver:

```php
final readonly class FactResolver
{
    public function __construct(
        private ObligationTargetResolver $obligations,
        private BalanceProjection $balances,   // yours
    ) {}

    public function resolve(FactRequest $request): ProcessFacts
    {
        return match ($request->kind) {
            FactKind::Outstanding => ProcessFacts::forRequest(
                $request,
                ...$this->obligations->outstanding(...$request->orders),
            ),
            FactKind::AllocatedBySource => ProcessFacts::forRequest(
                $request,
                ...$this->obligations->allocatedBy($request->fundingSource->expect('names its source'), ...$request->orders),
            ),
            FactKind::AvailableBalance => ProcessFacts::forBalances(
                $request,
                ...$this->balances->availableFor(...$request->orders),
            ),
        };
    }
}
```

### Three rules

**Answer in the order asked.** Return targets in the same order the orders were named. That order is
the priority a multi-order lender advance funds in, so getting it wrong does not fail; it quietly funds
the wrong order first.

**Wrap the answer with the request that produced it**, as above. `ProcessFacts` checks the answer
against the request and gives the saga `None` on any mismatch: the wrong kind, the wrong funding source,
a different list of orders, or an order left out. A saga that receives `None` moves no money. That is
deliberate, because an incomplete answer would under-distribute and a wrong ceiling could reverse a
customer's own deposit.

**Answer from projections, never from aggregate repositories.** The repositories have no query methods
by design.

A slightly stale answer is acceptable. The Allocation aggregate still enforces the real caps, so a stale
`outstanding` figure produces a corrected allocation (and an overpayment fact if money spills), never an
over-allocation.

---

## Applying effects

A reaction is an ordered list of effects. Apply them in that order, after any earlier reaction of the
same process, and skip any whose `EffectKey` you have already applied:

```php
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Process\DeadlineInstruction;

foreach ($reaction->effects() as $effect) {
    if ($this->alreadyApplied($effect->key)) {
        continue;
    }

    match (true) {
        $effect->effect instanceof AddressedCommand    => $this->command($effect->effect),
        $effect->effect instanceof DeadlineInstruction => $this->deadline($effect->effect),
        default                                        => $this->notify($effect->effect),
    };

    $this->markApplied($effect->key);
}
```

Iterate `effects()`, not the per-kind accessors. `commands()`, `deadlines()` and `notifications()` are
for inspection and tests. Applying from them separately can, for example, apply a new deadline before the
cancellation of the old one it replaces.

An effect that throws is not always a refusal. [When something keeps failing](#when-something-keeps-failing)
says which failures to retry, when to stop, and how little to hold back while you do.

### Commands

An `AddressedCommand` names the aggregate stream (`$target`) and the instruction (`$command`). Your
command handler retrieves the aggregate, calls the matching method and persists it:

```php
private function command(AddressedCommand $addressed): void
{
    $apply = fn (): mixed => $this->handlers->handle($addressed->target, $addressed->command);

    $addressed->causation->mapOrElse(
        static fn (): mixed => $apply(),
        fn (string $causation): mixed => $this->causation->within($causation, $apply),
    );
}
```

**The `within()` call is required.** When a saga issues a command through `withCausedCommand()`, it
only accepts resulting facts that carry the same causation id. `CausationContext::within()` sets the
id for the duration of the closure, and `CausationMessageDecorator` (sharing the same
`CausationContext` instance) stamps `causation_id` onto every message recorded inside it. The context
is restored afterwards, even if the closure throws.

Leave it out and the saga never sees a fact it can accept. It stalls with a money-moving command already
issued and no error anywhere. That failure mode is deliberate: a stall is visible and recoverable, while
accepting an unattributed fact could close a dispute on money that never came back. Two flows really can
command the same movement (a chargeback and a refund reversing the same charge for the same amount), and
only causation tells them apart. A stall like this parks nothing and leaves nothing pending, so no
[failure alert](#what-an-operator-needs) fires. It shows only as a process that stays open far longer
than its flow should take.

### The commands sagas emit

Your command handler has to translate every command the sagas you run can emit. There are twelve:

| Command | Emitted by | `$target` | Apply with |
|---|---|---|---|
| `SetPaymentDeadline` | `OrderSettlementProcess` | `OrderId` | `$order->setPaymentDeadline($c->deadlineId, $c->deadlineAt)` |
| `ExpireOrder` | `OrderSettlementProcess` | `OrderId` | `$order->expire($c->expiredAt)` |
| `ApplyBalanceToOrder` | `OrderSettlementProcess` | `CustomerBalanceId` | `$balance->applyToOrder($c->orderId, $c->amount, $effect->key->value)`, which returns a `Result` (below) |
| `RecordBalanceShortfall` | `OrderSettlementProcess` | `CustomerBalanceId` | `$balance->recordShortfall($c->orderId, $c->amount)` |
| `ReleaseBalanceShortfall` | `OrderSettlementProcess` | `CustomerBalanceId` | `$balance->releaseShortfall($c->orderId, $c->reason)` |
| `AllocateFunding` | `OrderSettlementProcess`, `AuthCaptureProcess`, `DirectDebitCollectionProcess`, `LenderAdvanceProcess`, `ChargebackProcess` (caused, when a dispute is won), `RefundProcess` (caused, when the provider reverses a refund) | `AllocationId` | `$allocation->allocate($c->source, $c->offered, $c->capacity)` |
| `CloseAllocation` | `OrderSettlementProcess`, when the order is cancelled or expires | `AllocationId` | `$allocation->close()` |
| `ReverseAllocation` | `RefundProcess`, `ChargebackProcess` and `LenderAdvanceReturnProcess` (all caused) | `AllocationId` | `$allocation->reverse($c->source, $c->obligation, $c->amount)` |
| `VoidAuthorization` | `AuthCaptureProcess` | `PaymentId` | release the hold at the provider (`SupportsAuthorizeCapture::void()`), then `$payment->void($c->authorization)` |
| `ExpireAuthorization` | `AuthCaptureProcess` | `PaymentId` | `$payment->expireAuthorization($c->expiredAt)` |
| `RecoverChargeback` | `PrepaymentChargebackProcess` | `CustomerBalanceId` | `$balance->recoverChargeback($c->payment, $c->dispute, $c->claim)` |
| `RestoreChargebackRecovery` | `PrepaymentChargebackProcess` | `CustomerBalanceId` | `$balance->restoreChargebackRecovery($c->payment, $c->dispute)` |

In each case: retrieve the aggregate named by `$target`, make the call, persist. "Caused" commands must
be applied inside `CausationContext::within()`, as above.

Pass the effect's `EffectKey` value as the third argument. Your applier skips keys it has marked
applied, but a crash between persisting the balance and marking the key leaves the effect to run again;
named by its key, the second application records nothing and answers `Ok` with the amount first applied.
The key names the process as well as the event, so two orders drawing on one balance while handling the
same message never share one.

`ApplyBalanceToOrder` is the one whose refusal is a value. `applyToOrder()` returns
`Result<Money, BalanceRejection>`; a rejection records nothing, so there is nothing to persist. Log it
and move on. The saga never hears about a rejection, because nothing was recorded: it keeps waiting,
and the order's payment deadline still runs, so an order nobody pays still expires. If you know the
draw failed, ask the customer to pay another way.
[examples/support/CommandHandler.php](../examples/support/CommandHandler.php) handles the
`OrderSettlementProcess` commands this way, and [reference/sagas.md](reference/sagas.md) lists each
saga's commands next to the events that trigger them.

### Deadlines

```php
use JoelButcher\Billing\Contracts\Process\CancelDeadline;
use JoelButcher\Billing\Contracts\Process\ScheduleDeadline;

private function deadline(DeadlineInstruction $instruction): void
{
    match (true) {
        $instruction instanceof ScheduleDeadline => $this->scheduler->schedule(
            $instruction->id(),
            $instruction->at,
            $instruction->firing(),   // the DeadlineFired to deliver back; keep $instruction->process with it
        ),
        $instruction instanceof CancelDeadline => $this->scheduler->cancel($instruction->id()),
    };
}
```

### Notifications

Anything that is neither a command nor a deadline instruction is a business fact for your application:
`PaymentChargedBack`, `RefundSettled`, `SettlementDiscrepancyEscalated`, `OverlappingTopUpClaimEscalated`, `TopUpClaimAwaitingBalanceEscalated`,
`FallbackPaymentMethodRequested` and the rest of `Core\Process\Notification`. Publish them on your own
bus. [reference/sagas.md](reference/sagas.md) lists which saga emits which.

---

## Opening allocations

No saga opens an allocation. When an order is placed with a positive amount due, open one for it:

```php
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Infra\Allocation\Allocation;

// in your handler for billing.order.placed
if ($placed->totals->amountDue->isPositive()) {
    $allocations->persist(Allocation::open(
        AllocationId::fromString('alloc-' . $orderId->value),   // deterministic: see "Choosing ids"
        $orderId,
        $placed->totals->amountDue,
    ));
}
```

An order placed at zero needs no allocation (one cannot be opened for a zero total), and
`OrderSettlementProcess` settles it on the spot.

**Your resolver is what connects the saga to that stream.** `OrderSettlementProcess` never knows the
allocation id. When it needs to allocate, it asks for the order's outstanding amount, and your
`ObligationTargetResolver` answers with `ObligationTarget` values that carry the allocation id. That id
is the `$target` of the `AllocateFunding` command the saga emits. So your obligation projection must
record each order's allocation id when it sees `billing.allocation.opened`, and return it in every answer. If
it cannot find an allocation for an order, the saga gets no usable answer and allocates nothing.

**Keep answering for an order after it ends.** When an order is cancelled or expires,
`OrderSettlementProcess` asks for its outstanding amount to find the stream and commands
`CloseAllocation`. Money that arrives later, such as a direct debit that confirms after the
cancellation, is still offered to that stream and recorded as an overpayment. A resolver that drops
ended orders leaves that money with nowhere to go: `DirectDebitCollectionProcess` then raises
`CollectionUnallocated` instead of allocating it.

[examples/05-process-runner.php](../examples/05-process-runner.php) opens allocations in a handler,
and [examples/support/ReadModel.php](../examples/support/ReadModel.php) projects them into resolver
answers.

## Driving an order's paid state

No saga marks an order paid. Paid state comes from allocation (see [concepts.md](concepts.md)), and
your own handler maps an order's allocated total onto the order:

```php
match (true) {
    $allocated->isZero()         => $order->markUnpaid(),
    $allocated->isLessThan($due) => $order->markPartiallyPaid($allocated),
    default                      => $order->markPaid($allocated),
};
```

Run it on `billing.allocation.recorded` (except for an order in a refund state), after the
`PaymentChargedBack` notification, after `LenderAdvanceReturned` for a clawback, after
`LenderAdvanceEndingReturned` when its `owedAgain` is positive (once its `undone` is counted as refunded),
and when a refund settles against an order that is only partially paid. **Do not run it on every `billing.allocation.reversed`**: a refund reverses allocation too, and
recomputing paid state then would move a paid order to `partially_paid`, after which
`markPartiallyRefunded()` throws. Refunded state comes from the `RefundSettled` notification.
Zero gets its own command because `markPartiallyPaid()` refuses a zero amount.

Orders placed with a zero amount due never receive an allocation, so this handler never sees them. If
your read model needs them `paid`, call `markPaid()` with a zero amount when you see their
`billing.order.placed`. [guides/ordering.md](guides/ordering.md#paid-state-driven-by-allocation-applied-by-you)
covers both cases in full.

## The handlers the sagas rely on

The sagas decide money movements. These steps are left to handlers you write:

| When | Your handler | Why no saga does it |
|---|---|---|
| `billing.order.placed` with a positive amount due | Open the order's allocation ([above](#opening-allocations)) | The allocation id is your naming choice, and your resolver must find it |
| `billing.allocation.recorded`; `PaymentChargedBack`; `LenderAdvanceReturned` for a clawback; `LenderAdvanceEndingReturned` with a positive `owedAgain`, after its `undone` is counted | Recompute paid state ([above](#driving-an-orders-paid-state)) | Paid state is a read of allocation totals, applied to the order |
| `RefundSettled`; `LenderAdvanceReturned` for a refund to the lender; `LenderAdvanceEndingReturned` for its `undone` | `markPartiallyRefunded()` or `markRefunded()` with the cumulative total, or recompute paid state if the order is only partially paid | See [guides/ordering.md](guides/ordering.md#refunded-state) |
| A refund to stored balance succeeds at your end | Credit the balance (`CreditOrigin::refundToBalance`) and call `succeed()` on the refund | No gateway is involved; see [guides/refunds.md](guides/refunds.md) |
| `billing.payment.captured` for a payment that funds no order (a top-up) | Credit the customer's balance with `CreditOrigin::prepaymentFor($paymentId, $captured->reference, $captured->gatewayEventId)`, under the payment's `correlation_id` | Which balance a top-up funds is your mapping; the credit is how `PrepaymentChargebackProcess` learns it ([below](#a-top-up-charged-back)) |
| `billing.balance.chargeback_recovered`; `billing.balance.chargeback_recovery_restored`; `billing.balance.chargeback_owed_settled` | Post `ChargebackRecoveryTransactionFactory::forRecovery()`, `forRestoration()` or `forOwedSettlement()` | Sagas never touch the ledger; see [guides/customer-balance.md](guides/customer-balance.md#the-ledger-side) |
| `billing.allocation.overpayment_detected` | Refund the excess or credit it to the customer's balance | Only you know which the customer wants; see [guides/allocation.md](guides/allocation.md) |
| Any event that moves money | Post to the ledger | Sagas never touch the ledger; see [guides/ledger.md](guides/ledger.md#who-posts-what) |
| A credit note or refund against an agency placement | Decide it on the placement's stream, then post its split ([below](#reversing-an-agency-placement)) | The placement, not a saga, knows what earlier reversals left |
| `billing.order.placed` for an order collected as a principal's agent | Settle the components under the principal's terms, then post and book the placement ([below](#settling-a-placements-tax-under-the-principals-terms)) | Who settles each tax code is a fact of the principal's terms at that instant |
| `FallbackPaymentMethodRequested` and the other notifications | Tell the customer, alert operations | Notifications are business facts for your application |

### A top-up charged back

A top-up is a payment that funds no order, credited to the customer's balance. `ChargebackProcess` never
starts for it, because there is no allocation to reverse; `PrepaymentChargebackProcess` recovers it from the
balance instead. It needs two things from you.

First, credit the top-up naming its payment and the capture's charge reference, and carry the payment's
`correlation_id` onto the command, so the `billing.balance.credited` it records reaches the payment's saga. The
charge is what a later withdrawal refunds; a top-up credited without it can never be withdrawn. The
capture's gateway event makes a redelivered `billing.payment.captured` credit nothing more:

```php
use JoelButcher\Billing\Contracts\CustomerBalance\CreditOrigin;
use JoelButcher\Billing\Contracts\Payments\PaymentId;

// Your handler for billing.payment.captured, when the payment named no order.
$balance = $balances->retrieve($balanceIdFor($customer));
$balance->credit(
    $captured->amount,
    CreditOrigin::prepaymentFor(PaymentId::fromString($paymentId), $captured->reference, $captured->gatewayEventId),
);
$balances->persist($balance);
```

Second, apply its two commands to that balance, as in [the commands table](#the-commands-sagas-emit).
Neither carries a causation: the balance's own fact names the payment and the dispute, and records at
most one recovery and one restoration per dispute, so a re-applied command records nothing.

On `billing.payment.disputed` the saga raises `PaymentChargedBack` with no orders at once and commands
`RecoverChargeback`. The balance gives up the card cash it holds and records the rest as owed
(`chargebackOwedIn()`); it never goes negative, and credit you granted is never taken back. A balance that settles shortfalls from credit takes what is owed
from the next credit ([below](#settling-shortfalls-from-new-credit)); otherwise invoice it or write it
off as your terms say. On a win the saga
commands `RestoreChargebackRecovery`, and `PaymentDisputeClosed` follows either outcome once the balance
has acknowledged. Post both balance facts with `ChargebackRecoveryTransactionFactory`, beside the
`chargeback` and `chargeback_reversal` you already post for the payment.

### Settling shortfalls from new credit

A prepaid customer can run out of credit with usage still to pay. Opt their balance in, and the next
credit pays what they owe before any of it is spendable. If you have already collected any chargeback
debt the balance holds (`chargebackOwedIn()`) some other way, record that first, or the next credit collects it
again. Debt you have given up on is a write-off instead, which the restoration of a won dispute keeps
apart, since there is nothing to give back. Each names the reference you hold it under, so a redelivered
command records nothing:

```php
// Already invoiced and paid: the balance must not take it from the next top-up too.
$balance->recordOwedPaidElsewhere($topUpPaymentId, $disputeEventId, Money::of('15.00', 'GBP'), 'inv-0042');

// Uncollectable: post it with ChargebackRecoveryTransactionFactory::forOwedWriteOff().
$balance->writeOffOwed($otherPaymentId, $otherDisputeEventId, Money::of('5.00', 'GBP'), 'wo-0007');

$balance->settleShortfallsFromCredit();   // records billing.balance.shortfall_settlement_enabled
$balances->persist($balance);
```

Three things are then yours.

First, answer `AvailableBalance` with `settlesShortfalls: true` for that balance. `OrderSettlementProcess`
then draws on it with one command, `RecordBalanceShortfall` for everything the order has left to fund: the
balance claims the remainder and, in the same write, pays what it holds in the order new credit would:
chargeback debt, then older claims, and this claim last. No credit can land between a separate claim and
draw, a stale read can never leave part of the order unclaimed, and two orders planned on the same credit
each claim what the other left. If you opted the balance out after the saga read it, the balance still
records the claim, draws for that order alone and releases the claim at once, so the saga never waits on
it. No `FallbackPaymentMethodRequested` is raised for what that draw left, because the saga cannot tell
that release from one you make by hand once another payment has paid the order; the payment deadline acts
on it, so opt a balance out before you change what you answer for `settlesShortfalls`, not after. The saga commands `ReleaseBalanceShortfall`, with a reason, as soon as other money reaches the order while
it is collected (a one-shot card payment it follows, credit applied by hand from any balance, or a
lender's advance), or the order is paid. An order whose remainder is claimed on the balance stays open
while the claim does: the payment deadline expires nothing until the claim is paid, released or written
off. Close a claim whose receivable you give up with `writeOffShortfall()`; the saga then expires the
order if its deadline has passed. The balance answers every release of a claim it still holds, even one
already settled in full, naming what settled it, and the saga closes the claim once it has seen
settlements worth that much. Money from an authorization or a direct debit is followed by other sagas and
does not release the claim: call `releaseShortfall($orderId, ShortfallReleaseReason::PaidElsewhere)`
yourself when such a payment is taken for an order with a claim.

Second, keep crediting as you do now. Each `credit()` records `billing.balance.credited` and then, in the same
write, `billing.balance.chargeback_owed_settled` for what chargebacks left owed and `billing.balance.applied_to_order`
with `settles_shortfall` set for each open claim, oldest first. A redelivered top-up credits nothing, so
it settles nothing.

Third, add `ShortfallCorrelationMessageDecorator` to the balance repository's decorator chain, after your
own correlation decorator. A settlement is recorded inside the credit's unit of work, but the saga that
allocates it is keyed by the order's correlation. The decorator stamps every shortfall fact (the claim,
its release, and each settlement) with the order's `correlation_id`, which it asks your
`OrderCorrelations`. Answer none for an order you do not know, and the fact keeps the correlation it has:

```php
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ports\OrderCorrelations;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Infra\Shared\ShortfallCorrelationMessageDecorator;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

final readonly class OrderCorrelationLookup implements OrderCorrelations
{
    /** @return Option<CorrelationId> */
    public function correlationOf(OrderId $order): Option
    {
        $correlation = $this->orders->correlationFor($order->value);   // yours: null when unknown

        return $correlation === null ? None() : Some(CorrelationId::fromString($correlation));
    }
}

$decorator = new MessageDecoratorChain(
    // ... the chain from "The decorator chain" above, your CorrelationDecorator included ...
    new ShortfallCorrelationMessageDecorator(new OrderCorrelationLookup($orders)),
);
```

A release or a hand application made outside that chain needs the order's correlation as well, or the
saga never sees it. If a settlement still reaches a process holding no claim for it, that process raises
`ShortfallSettlementUnclaimed` rather than dropping the money silently: route it to someone who can
allocate the payment by hand. The order's own saga then stays open, because its claim's release counted
that settlement; deliver the settlement to it under the order's correlation and it allocates and closes.

Your lookup must never throw. It runs while the balance's write is stored, and that write also holds the
credit that made the settlement, so the decorator treats a throw as none rather than lose the credit.
The trade-off is the same as for an unknown order: the settlement keeps the credit's correlation, goes
astray as above, and the order's saga waits for it. Answer none deliberately, and alert on it, rather
than letting a lookup failure decide.

Post `billing.balance.chargeback_owed_settled` with `ChargebackRecoveryTransactionFactory::forOwedSettlement()`
(a `balance_debit`), and a settling application as the `balance_debit` you post for any spend on an
order. Debt paid elsewhere is yours to post the way you received it. Post a write-off with
`forOwedWriteOff()`, and when the dispute is won post `forRestoredWriteOff()` beside `forRestoration()`,
so `bad_debt` gives back the loss. Credit pushed to a provider-held
balance is not covered: `pushGatewayCredit()` settles nothing.

### Reversing an agency placement

Book each agency placement on its own stream when you post it
(`AgencyPlacement::book()`). When a credit note or refund gives some of it back, decide
it there first and post the split it returns. Do both writes in one database transaction:

```php
use JoelButcher\Billing\Contracts\Ledger\AgencyPlacementId;
use JoelButcher\Billing\Contracts\Ledger\AgencyReversalOutcome;
use JoelButcher\Billing\Contracts\Ledger\AgencyReversalRejection;
use JoelButcher\Billing\Core\Ledger\AgencyPostingPolicy;

public function handle(Transaction $creditNote, OrderId $orderId): void
{
    $this->db->transaction(function () use ($creditNote, $orderId): void {
        $placement = $this->placements->retrieve(AgencyPlacementId::forOrder($orderId));
        $decided = $placement->reverse($creditNote);
        $this->placements->persist($placement);   // a stale version throws: retry the whole handler

        $decided->match(
            err: fn(AgencyReversalRejection $rejection) => $this->refuseCancellation($orderId, $rejection),
            ok: function (AgencyReversalOutcome $outcome) use ($creditNote): void {
                if ($outcome->isRedelivery()) {
                    return;   // posted when it was first recorded
                }

                $ledger = $this->ledgers->retrieve($this->ledgerId);
                $ledger->recordTransaction(
                    $creditNote,
                    new AgencyPostingPolicy()->postReversal($creditNote, $outcome->split, $this->chart),
                )->unwrap();
                $this->ledgers->persist($ledger);
            },
        );
    });
}
```

A redelivered credit note comes back as a redelivery and posts nothing. A second, different
cancellation that would give back more than is left comes back as an `Err`.

### Settling a placement's tax under the principal's terms

When a principal settles some tax codes with the authority itself, record that on its terms stream
(`electTaxPassThrough()`, `revokeTaxPassThrough()`, each from an instant). Your placement handler then
reads the terms and settles the components under them before posting and booking, in one database
transaction like the reversal:

```php
use JoelButcher\Billing\Contracts\Ledger\AgencyPlacementId;
use JoelButcher\Billing\Contracts\Ledger\PrincipalTermsId;
use JoelButcher\Billing\Core\Ledger\AgencyPostingPolicy;
use JoelButcher\Billing\Infra\Ledger\AgencyPlacement;

public function handle(OrderId $orderId, AgencyComponents $components, Instant $placedAt): void
{
    $this->db->transaction(function () use ($orderId, $components, $placedAt): void {
        $terms = $this->principalTerms->retrieve(PrincipalTermsId::forPrincipal($components->principal));
        $components = $components->settledUnder($terms, $placedAt);

        $source = JournalSource::fromEvent("billing.order.placed:{$orderId->value}");
        $ledger = $this->ledgers->retrieve($this->ledgerId);
        $ledger->recordEntry(
            $source,
            new AgencyPostingPolicy()->postPlacement($source, $placedAt, $components, $this->chart),
        )->unwrap();
        $this->ledgers->persist($ledger);

        $this->placements->persist(AgencyPlacement::book(
            AgencyPlacementId::forOrder($orderId),
            $components,
            $placedAt,
        ));
    });
}
```

A code the principal settles is credited to `principal_tax_creditor:{principal}`; every other code to
`tax_liability:{code}`. The placement keeps that routing, so the reversal handler above needs no change:
the split it posts carries it. Pay the principal its tax with
`RemittanceTransactionFactory::forPayment()`, which splits one bank payment into the share's
`principal_remittance` and the tax's `principal_tax_remittance` (leaving out a half that comes to zero). Each half
gets its own external reference, so reconciliation never mistakes one for the other; group the two by
their provenance, which carries the payment reference:

```php
foreach (RemittanceTransactionFactory::forPayment($shareId, $taxId, $principal, $paid, $taxOwed, $paymentRef, $paidAt) as $fact) {
    $ledger->recordTransaction($fact, $this->policy->post($fact, $this->chart))->unwrap();
}
```

To withdraw an election before it starts, revoke it at its own instant and pass the instant you decide
it at as `$asOf` (`revokeTaxPassThrough($code, $electedFrom, $asOf)`); the core reads no clock. See [guides/ledger.md](guides/ledger.md#tax-the-principal-settles-itself).

`OrderSettlementProcess` stops collecting once it sees `billing.order.marked_paid`, so a missing paid-state
handler leaves every order collecting until its deadline expires it. The saga itself completes only
when the order is completed, refunded, partially refunded, expired or cancelled: until then it keeps
following payments that name the order, so a customer who pays again after a chargeback or clawback
settles the order. Call `complete()` on orders you have fulfilled so their settlement can be pruned.
The deadline is never re-armed after payment, so expire an order that falls back and is never paid
again. A partially paid order cannot be cancelled; cancelling is available only once a full reversal
has put the order back to `placed`. The saga closes on `billing.order.expired` or `billing.order.cancelled`.

## Taking a payment

No saga starts a payment or calls a gateway. Your checkout code does, under the same correlation id as
the order:

1. **Open the payment.** `Payment::initiate(new InitiatePayment(...))`, naming the order it
   funds, and persist it.
2. **Call the capability** from the registry (`charge()`, `authorize()`, `collect()`, ...). Pass an
   idempotency key derived from the payment id, such as `charge:{paymentId}`, so a retried request
   cannot charge twice.
3. **Record what came back.** On `Err(GatewayError)`, call `$payment->fail($error, ...)`; a retry is a
   new payment. On `Ok(GatewayAck)`, store the ack's reference against your payment id, because your
   webhook translator needs that lookup. Auth/capture and direct debit also record the ack
   (`authorize()`, `submit()`).
4. **Wait for the webhook.** It records the outcome (`capture()`, `confirm()`, `fail()`), and
   `OrderSettlementProcess` (or the auth/capture or direct-debit saga) allocates the money.

[guides/payments.md](guides/payments.md) covers each method family, and
[getting-started.md](getting-started.md) runs the whole path in memory.

## Gateway adapters

Implement only the capabilities your provider really supports, one class per capability. The example
below uses a fictional provider, Acme:

```php
use JoelButcher\Billing\Contracts\Ports\Gateway\ChargeRequest;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayAck;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Ports\Gateway\SupportsInstantCharge;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Shared\Instants;
use Psr\Clock\ClockInterface;
use Superscript\Monads\Result\Result;

use function Superscript\Monads\Option\Some;
use function Superscript\Monads\Result\Err;
use function Superscript\Monads\Result\Ok;

final readonly class AcmeInstantCharge implements SupportsInstantCharge
{
    public function __construct(private AcmeClient $acme, private ClockInterface $clock) {}

    public function provider(): Provider
    {
        return Provider::fromString('acme');
    }

    /** @return Result<GatewayAck, GatewayError> */
    public function charge(ChargeRequest $request): Result
    {
        try {
            $charge = $this->acme->createCharge(
                amountMinor:    $request->amount->getMinorAmount()->toInt(),
                currency:       $request->amount->getCurrency()->getCurrencyCode(),
                paymentMethod:  $request->paymentMethod->id,                    // a gateway-side token
                customer:       $request->customer->unwrapOr(null)?->id,
                idempotencyKey: $request->idempotencyKey->toString(),
            );
        } catch (AcmeApiException $e) {
            return Err(new GatewayError(
                provider:     $this->provider(),
                code:         'charge_failed',
                message:      $e->getMessage(),
                retryable:    $e->isTransient(),
                providerCode: Some($e->errorCode()),
            ));
        }

        return Ok(new GatewayAck(
            ref: new ExternalRef($this->provider(), 'charge', $charge->id),
            acknowledgedAt: Instants::now($this->clock),
        ));
    }
}
```

Four rules:

- **Return a `Result`; do not throw.** Declines, timeouts and rejections are expected outcomes. Set
  `retryable` honestly, because the caller's retry policy depends on it.
- **Pass `$request->idempotencyKey` to the provider's own idempotency mechanism.** That is what stops a
  retried charge charging twice.
- **An ack is not a transaction.** `GatewayAck` means the provider accepted the instruction and gave you
  a reference. The outcome arrives later, by webhook. Keep the ack's reference in your read model so you
  can find the payment when the webhook comes. Do not call `requireAction()` to record an ack; that moves
  the payment into the payer-action (3-D Secure) state and is only for when the provider asks the payer
  to do something.
- **Never handle card numbers.** Every reference in a request is a gateway-side token (`ExternalRef`).

| Capability | Methods |
|---|---|
| `SupportsInstantCharge` | `charge(ChargeRequest)` |
| `SupportsAuthorizeCapture` | `authorize(AuthorizeRequest)`, `capture(ExternalRef, Money)`, `void(ExternalRef)` |
| `SupportsIncrementalAuthorization` | `incrementAuthorization(ExternalRef, Money)` |
| `SupportsAuthorizationReversal` | `reverseAuthorization(ExternalRef, Money)` |
| `SupportsMandates` | `collect(CollectionRequest)` |
| `SupportsRecurring` | `chargeStoredCredential(RecurringChargeRequest)` |
| `SupportsRefunds` | `refund(ExternalRef, Money, RefundReason)` |
| `SupportsCustomerBalance` | `credit(...)`, `debit(...)`, `fetch(ExternalRef)` |

All of them return `Result<GatewayAck, GatewayError>`, except `SupportsCustomerBalance::fetch()`,
which returns the provider-held balance.

### The registry

`GatewayRegistry::forCapability($capability, $provider)` returns the adapter for one capability and
provider:

```php
final class ConfiguredGatewayRegistry implements GatewayRegistry
{
    /** @param array<class-string, array<string, PaymentGateway>> $gateways capability => provider => adapter */
    public function __construct(private array $gateways) {}

    public function forCapability(string $capability, Provider $provider): PaymentGateway
    {
        $gateway = $this->gateways[$capability][$provider->value] ?? null;

        if (! $gateway instanceof $capability) {
            throw new LogicException("No [{$capability}] gateway is registered for [{$provider->value}].");
        }

        return $gateway;
    }
}
```

Throwing is correct here. You choose which capabilities each provider has, so asking for one that is
missing is a wiring mistake. `Testing\Fakes\Gateway\SimpleGatewayRegistry` is a working implementation,
and it also checks at registration that an adapter really implements the capability it is registered
under. Never `match` on a provider name in your flows: if a flow needs to know what a provider can do,
ask the registry for the capability.

---

## Translating webhooks

Write one `GatewayEventTranslator` per provider. It is the only place a provider's payload shape should
appear, and it turns a `RawGatewayEvent` into zero or more core commands.

Most payment commands (`CapturePayment`, `FailPayment`, `ConfirmCollection`, …) do not carry a payment
id, so the translator also has to say which payment they are for. Either look the payment up by the
provider reference you stored from the ack, or send your payment id to the provider as metadata and read
it back from the webhook. Then address the command with the same `AddressedCommand` envelope your effect
applier already understands, so one command handler serves webhooks and sagas alike. This is a
trimmed version of [examples/support/AcmeEventTranslator.php](../examples/support/AcmeEventTranslator.php),
which also parses the payload defensively and builds the `FailPayment`:

```php
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayEventTranslator;
use JoelButcher\Billing\Contracts\Ports\Gateway\RawGatewayEvent;
use JoelButcher\Billing\Contracts\Ports\IdempotencyGuard;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\IdempotencyKey;
use JoelButcher\Billing\Core\Payments\Command\CapturePayment;

final readonly class AcmeEventTranslator implements GatewayEventTranslator
{
    public function __construct(
        private IdempotencyGuard $guard,
        private PaymentLookup $payments,   // yours: provider reference => PaymentId, from the stored acks
    ) {}

    /** @return iterable<AddressedCommand> */
    public function translate(RawGatewayEvent $event): iterable
    {
        // Parse first: a payload you cannot read throws before the event id is claimed,
        // so the provider's redelivery can still be processed once the parsing is fixed.
        $commands = match ($event->type) {
            'charge.succeeded' => [$this->captured($event)],
            'charge.failed'    => [$this->failed($event)],   // a FailPayment, built the same way
            default            => [],                        // events you do not model are not errors
        };

        if (! $this->guard->claim(IdempotencyKey::fromString("acme:{$event->eventId}"))) {
            return [];                                   // already handled
        }

        return $commands;
    }

    private function captured(RawGatewayEvent $event): AddressedCommand
    {
        $reference = new ExternalRef($event->provider, 'charge', $event->payload['charge_id']);

        return AddressedCommand::of(
            $this->payments->idForReference($reference),   // your projection
            new CapturePayment(
                amount:         Money::ofMinor($event->payload['amount'], $event->payload['currency']),
                reference:      $reference,
                gatewayEventId: $event->eventId,
                occurredAt:     $event->receivedAt,
            ),
        );
    }
}
```

- **Claim the provider's event id before anything acts on it.** Providers redeliver; that is normal.
  In production, claim inside the same transaction that applies the commands, so a crash between the
  two cannot lose the event.
- **Returning no commands is fine.** Most providers send events you do not model.
- **Emit core commands, never provider shapes.**
- **Verify the webhook signature in your HTTP layer**, before the translator runs.

Several payment methods take a `$gatewayEventId`: `capture()`, `confirm()`, `fail()`, `dispute()` and
`resolveDispute()`. The payment aggregate uses it to ignore a redelivered outcome, so pass the provider's
own event id through rather than minting a new one.
[examples/06-webhook-translation.php](../examples/06-webhook-translation.php) runs a complete translator,
including a redelivery.

A refund's outcomes have their own commands under `Core\Refunds\Command`: `SubmitRefund` for the
acknowledgement, `SucceedRefundFromGateway` for the provider's success webhook, and `FailRefund`. Each
names its `RefundId`, so address it to that refund. `SucceedRefundFromGateway` carries the provider's
refund reference, which lets it settle a refund whose acknowledgement was never recorded. They take no
gateway event id. A repeated acknowledgement or success under the reference the refund already holds
changes nothing, but a redelivered failure is refused: claiming the event id first is what keeps it
from reaching the aggregate twice. See
[Recording what the provider reports](guides/refunds.md#recording-what-the-provider-reports).

A withdrawal of unused balance works the same way on the balance stream: `SubmitBalanceWithdrawal`,
`MarkBalanceWithdrawalPaid` and `FailBalanceWithdrawal` under `Core\CustomerBalance\Command`, each
naming the `CustomerBalanceId` and `WithdrawalId`. Find the withdrawal from the refund reference its
`billing.balance.withdrawal_submitted` stored. Its outcomes are final too, so claim the event id first. See
[Paying credit back to the customer](guides/customer-balance.md#paying-credit-back-to-the-customer).

---

## Card and bank details stay with the provider

The core never stores card or bank details, and never needs them. Card numbers, expiry dates, security
codes, cardholder names, bank account numbers, sort codes and IBANs stay with your payment provider or
lender. The core holds only the provider's ids for them, such as a payment method token (`pm_…`), a
mandate id or a charge id. Each is an `ExternalRef`, which the core compares and never reads.

**Anything that reaches an event is permanent.** Event history cannot be edited, so a card or account
number written into one cannot be removed later. The core cannot tell a provider id from anything else,
so keeping these details out is your adapter's job. Two fields accept any string you give them:

- **The `id` of an `ExternalRef`.** Pass the provider's id. Never pass a masked card number, the last four
  digits or an account number, even for display.
- **`GatewayError::$message`**, which is written into `billing.payment.failed`. Pass the provider's decline text
  or your own wording. Never build it from the request you sent.

If your screens need a card's brand and last four digits, read them from the provider. Or keep them in
your own store, keyed by the provider's payment method id, where you can change or delete them.

---

## Lenders

The core ships no lender port. A lender's API and webhooks drive your own agreement workflow, which
decides what each lender event means; where one moves money, your handler records it on a lender
advance with one of the commands under `Core\Financing\Command` (`FundLenderAdvance`,
`RecordLenderCommission`, `RecordCommissionClawback`, `RecordAdvanceClawback`,
`RefundAdvanceToLender`), addressed with `AddressedCommand` like any webhook command. Claim the lender's
event id with your `IdempotencyGuard` first: the advance does not recognise a redelivered fact. See
[guides/financing.md](guides/financing.md).

---

## Ledger configuration

The ledger needs three choices from you. The shipped implementations are production-ready:

| Interface | Shipped |
|---|---|
| `ChartOfAccounts` | `DefaultChartOfAccounts`, `AgencyChartOfAccounts`, `SegregatedAgencyChartOfAccounts` |
| `HoldingBasisRouting` | `SingleBasis`, `BasisPerProvider` |
| `PostingPolicy` | `DefaultPostingPolicy`, plus the `PostingPolicies` registry for per-type overrides |
| `PlacementPolicy` | `DefaultPlacementPolicy`, `DeferredRevenuePlacementPolicy` |
| `PayoutBankRouting` (optional) | `SingleBank` (default), `BankPerCurrency` |

```php
$accounts  = new DefaultChartOfAccounts();
$placement = new DefaultPlacementPolicy();
$posting   = PostingPolicies::withFallback(new DefaultPostingPolicy(
    new BankPerCurrency(['GBP' => 'acme-bank-gbp', 'EUR' => 'acme-bank-eur']),
));
```

The ledger aggregate records what the policies produce, and both methods return
`Result<JournalSource, ClosedAccountingPeriod>`:

```php
$ledger->recordTransaction($transaction, $posting->post($transaction, $accounts))->expect('the period is open');

// An entry with no originating transaction, e.g. a placement. In production, handle Err(ClosedAccountingPeriod).
$ledger->recordEntry($source, $entry)->expect('the period is open');
```

Three things to know before you go live, all covered in [guides/ledger.md](guides/ledger.md):

- **Your handlers do the posting.** Nothing in the core posts to the ledger by itself. You react to
  events (`billing.order.placed`, `billing.payment.captured`, `billing.refund.succeeded`, …), build a `Transaction` with the
  matching factory, and record it.
- **Corrective documents that net to credit need a handler.** If you place adjustments, credit notes or
  recurring invoices, you must react to `billing.order.netted_to_credit` and book the credit through
  `CreditNoteTransactionFactory`, or the customer credit and its tax relief are never booked.
- **The agency chart records what you configure, and no more.** No regime's segregation,
  calculation, reconciliation or timing rules are built in, and whether an arrangement satisfies your
  regulator is your call. `AgencyChartOfAccounts` books
  the amount owed onward to a principal at placement, and settles it when you post a `PrincipalRemittance`
  (built with `RemittanceTransactionFactory::forPrincipal()`). A credit note or refund unwinds the
  principal's share only if you decide it on the placement's stream (`AgencyPlacement`,
  booked when you post the placement) and post the split with `AgencyPostingPolicy::postReversal()`;
  through your `PostingPolicy` it posts gross against contra-income. Tax a principal settles itself goes to
  `principal_tax_creditor:{principal}` only when you settle the placement's components under the
  principal's terms (`AgencyComponents::settledUnder()`); otherwise every code goes to
  `tax_liability:{code}`, which nothing in the core settles yet. `SegregatedAgencyChartOfAccounts` keeps
  customer, principal and operating money in separate bank accounts, and is built with the
  `HoldingBasisRouting` that decides which basis each bank leg is held on. See the README's
  [Money held for others](../README.md#money-held-for-others) section.

---

## Projections

The core ships no read models. Every read your application makes comes from a projection you build from
the message stream. There is no interface to satisfy; consume messages and write your tables.

| Projection | Feeds | Optional? |
|---|---|---|
| Obligation targets per order, with its allocation id | `ObligationTargetResolver` | No: sagas stall without it |
| Available customer balance per order | `AvailableBalance` facts | No: `OrderSettlementProcess` asks at every placement |
| Payment by provider reference | Your webhook translators | No, if you take payments |
| Order summary (state, amount due, deadline) | Your UI | Yes |
| Ledger account balances | Finance reporting | Yes |
| Settlement discrepancies | Operations queues | Yes |

---

## From in-memory to durable

The examples run everything in memory with a synchronous dispatcher. Production needs three more
decisions.

**The event store.** Use one of EventSauce's message repositories, such as
`eventsauce/message-repository-for-doctrine` or `eventsauce/message-repository-for-illuminate` (the
[Laravel page](laravel.md) shows the second). The package's ids are strings, not UUIDs, so configure
string id encoders, and give the repository a serializer built with the
[one class-name inflector](#the-class-name-inflector).

**Getting events to the runner and projections reliably.** `EventSourcedAggregateRootRepository`
writes the events and *then* hands them to the dispatcher. If the process dies between the two, or a
subscriber throws, the events are stored but your runner and projections never see them, and a saga
stalls with nothing reporting it. Make delivery reliable in one of two ways:

- **An outbox.** Write the events and an outbox record in the same database transaction, and let a
  relay deliver from the outbox to the runner and projections. EventSauce's `eventsauce/message-outbox`
  package provides this.
- **Read the store.** Have the runner and each projection read the stored stream in order from a
  checkpoint they save alongside their own writes, instead of being pushed messages.

Either way delivery becomes at least once, which the core is built for: sagas leave an empty reaction
for a message they have seen, effects carry stable `EffectKey`s, webhook-fed payment methods ignore a
gateway event id they have seen, and the ledger refuses a source it has already recorded. A synchronous
dispatcher is fine in tests and examples; do not rely on it for money in production.

**Where transactions begin and end.**

| Step | One transaction covers |
|---|---|
| A command handler | Retrieving one aggregate, calling it, persisting its events (plus the outbox record) |
| The process runner | Saving one saga's state **and** its effects (`ProcessStateStore::save()`) |
| Applying effects | Each effect, marked applied by its `EffectKey` in the same transaction that applies it |
| A webhook | Claiming the provider's event id **and** applying the commands it produced |

Never try to change two aggregates atomically. That is what the sagas are for: each step is its own
transaction, and the saga carries the flow across them.

Deliver one stream's messages in the order they were recorded. Projections and your paid-state handler
depend on it.

## When something keeps failing

At-least-once delivery and keyed effects make a retry safe. They do not decide what happens when a
retry fails again. A relay or effect applier that retries the same item for ever stalls everything
queued behind it. Nothing is lost, but nothing moves, and nothing reports it. Your relay and your
effect applier each need a failure policy.

### Three outcomes for an effect

- **Applied.** Mark its `EffectKey` applied, in the same transaction that applied it.
- **Refused.** The aggregate threw a `DomainException`, or answered with an `Err`, as
  `applyToOrder()` does for a balance draw. A refusal records nothing, and it gives the same answer
  however often you ask. Log it, mark the key applied, and carry on. The sagas are built to live with
  refusals. An order paid just before its deadline refuses `ExpireOrder`, and the settlement saga moves
  on when `billing.order.marked_paid` arrives. A refused balance draw leaves the payment deadline running.
- **Failed.** Anything else: a database or network error, a gateway timeout, a bug in your handler.
  The effect may well succeed later, so retry it.

A message the relay cannot deliver is a failure in the same sense, whatever the reason.

### Retry, then park

Retry a failure a bounded number of times, with back-off. Five attempts is a reasonable default; make
it configurable. When the last attempt fails, **park** the item. Record how many attempts were made,
the last error and when it was parked, then stop retrying it. A parked item stays where it is until an
operator acts on it.

### Hold back only what has to wait

A parked item must hold back everything queued behind it that depends on its order, and nothing else.
The core needs exactly two orderings:

- **Effects, per process instance.** Apply the effects of one `ProcessStateKey` in the order they were
  saved, across all of its reactions, not only within one. A deadline that one reaction cancels and the
  next one re-arms must not be re-armed first.
- **Messages, per stream.** Deliver one aggregate stream's messages, within one tenant, in the order
  they were recorded.

Nothing is ordered across process instances or across streams. When one saga's effect follows from
another's, it follows through the event stream: the second saga reacts to the event the first effect
recorded, so it cannot run ahead of it. Effects of different instances that reach the same aggregate
are already guarded there. Allocation caps an arrival and reports the excess, and it refuses a reversal
larger than what is allocated. That is also why you may run one worker per `ProcessStateKey`. For other
instances, a parked effect looks like a slow one.

So when an effect is parked, later effects of the **same process instance** wait behind it, and every
other process, in this tenant and others, keeps applying. When a message is parked, later messages of
the **same stream** wait behind it, and every other stream keeps flowing. Holding back a whole tenant,
or the whole relay, still preserves order, but it turns one bad item into an outage. Do not skip past a
parked item: running ahead of it breaks the ordering above.

### What an operator needs

A stall is safe only while someone can see it and act on it:

- **An alert when something is parked.** Include the tenant, the process key or stream, the effect key
  or event id, the attempt count and the last error. Raise it once, as an event your application can
  listen to and as an error-level log line.
- **A way to list, inspect, retry and discard parked items.** Retrying is safe: sagas tolerate
  redelivery, and an effect whose key was applied in the meantime is skipped. A successful retry
  releases what was held behind the item, in order. Discarding is a business decision, not a cleanup.
  The saga waiting on that effect never hears back and stays open, visibly, until someone resolves it.
- **Lag and depth.** Relay lag, outbox depth, the oldest pending effect and the number of parked items,
  per tenant. Without these, a stall that has not yet parked anything is invisible.

### Notifications leave last

Publish a notification only after the transaction that marks its effect applied has committed. A
listener that runs inside that transaction can see a rollback undo the very effect it was told about,
and a retry then tells it again. If you cannot publish after the commit, every listener must be
idempotent and must not call anything outside your database.

[examples/08-failure-handling.php](../examples/08-failure-handling.php) parks a failing effect,
keeps another order settling, and releases the held effects when the fault is fixed.

## Troubleshooting

**A `LogicException` naming a missing header** (`__event_id`, `tenant_id`, `correlation_id`). A
decorator is missing from the chain. Compare yours with [The decorator chain](#the-decorator-chain).

**An order stays `placed` after its payment was captured.** Check, in order: the payment was recorded
under the order's correlation id; an allocation was opened for the order; your resolver returns that
allocation id; the runner applied the `AllocateFunding` effect; your paid-state handler runs on
`billing.allocation.recorded`.

**A saga holds a capture and never allocates it.** It is waiting for a fact. `OrderSettlementProcess`
asks for the customer's available balance at every placement; answer "no credit" with an explicit zero
`AvailableBalance`, never by leaving the question unanswered. See [Resolving facts](#resolving-facts).

**A refund or chargeback saga never completes.** The allocation reversal it commanded was applied
without its causation. Apply caused commands inside `CausationContext::within()`; see
[Commands](#commands).

**`ConcurrentProcessModification` retries run out.** Two workers keep handling messages for the same
saga instance. Deliver one saga instance's messages to one worker at a time (partition by
`ProcessStateKey::key()`), or raise the retry cap.

**`markPartiallyRefunded()` throws on a paid order.** Your paid-state handler ran on the refund's
`billing.allocation.reversed` and moved the order to `partially_paid` first. See
[Driving an order's paid state](#driving-an-orders-paid-state).

---

## Integration checklist

Ports:

- [ ] A PSR-20 clock returning the current time
- [ ] `IdGenerator` producing sortable ULIDs
- [ ] `IdempotencyGuard` with an **atomic** claim
- [ ] `DeadlineScheduler` that is durable, cancellable and re-armable
- [ ] `ProcessStateStore` with compare-and-set **and** state-plus-effects in one write
- [ ] `ObligationTargetResolver` over a projection, answering in the order asked
- [ ] Available-balance facts from your balance projection, including explicit zeros
- [ ] A gateway adapter per capability you use, and a `GatewayRegistry`
- [ ] A `GatewayEventTranslator` per provider, claiming the provider's event id
- [ ] Adapters that pass provider ids, never card or bank details, into `ExternalRef` and `GatewayError`
      messages
- [ ] A handler that records your lender's advances, if you offer point-of-sale finance
- [ ] Eight aggregate repositories
- [ ] A `ChartOfAccounts`, a `PostingPolicy` and a `PlacementPolicy`
- [ ] Handlers that post ledger transactions, including one for `billing.order.netted_to_credit` if you place
      corrective documents
- [ ] A durable event store, and reliable delivery to the runner and projections (an outbox, or
      projections that read the store)

Wiring:

- [ ] One class-name inflector naming events, aggregate-id types and aggregate roots, shared by the
      repositories, `DefaultHeadersDecorator` and the serializer
- [ ] Decorators stamping time of recording, event id, `tenant_id`, `causation_id` and `correlation_id`
- [ ] A saga factory that supplies each saga's window and restores saved state
- [ ] A process runner: correlate, route, load, resolve facts, handle, save
- [ ] Workflow-wide routing that runs every stored instance
- [ ] Handle again from fresh state on `ConcurrentProcessModification`, with a retry cap
- [ ] An effect applier iterating `effects()` **in order** per process instance, skipping applied
      `EffectKey`s
- [ ] A failure policy for the relay and the effect applier: bounded retries, then park, holding back
      only the same stream or process instance; an alert on park; an operator retry; lag and depth
      figures
- [ ] `CausationContext::within()` around every caused command
- [ ] Deadline firings delivered to the **saga**, never to an aggregate
- [ ] A command handler for all thirteen saga commands, persisting nothing on a rejected balance draw
- [ ] If any balance settles shortfalls from credit: `settlesShortfalls` on your `AvailableBalance`
      answers, `ShortfallCorrelationMessageDecorator` (with your `OrderCorrelations`) in the balance
      repository's chain, a handler for `ShortfallSettlementUnclaimed`, and any chargeback debt you
      already collected recorded with `recordOwedPaidElsewhere()` (or given up with `writeOffOwed()`)
      before you opt the balance in
- [ ] A handler on `billing.order.placed` that opens the order's allocation, and a resolver that returns its id
- [ ] A handler that turns allocation totals into order paid state, run on `billing.allocation.recorded` and
      after chargebacks and clawbacks (not on every reversal)
- [ ] A `RefundSettled` handler, also run for a refund to the lender, that marks orders partially refunded
      or refunded
- [ ] A top-up handler that credits the balance with `CreditOrigin::prepaymentFor()`, naming the payment,
      its captured charge and the capture's gateway event, under the payment's `correlation_id`
- [ ] `complete()` called on fulfilled orders, so their settlement process can close

Verifying:

- [ ] A test that every saga you intend to run is in the factory
- [ ] Your `ProcessStateStore` tested under real concurrency
- [ ] Your effect applier tested by applying one reaction twice

[testing.md § Testing your adapter](testing.md#testing-your-adapter) has a test for each.
