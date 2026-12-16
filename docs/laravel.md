# Laravel

## The adapter

[`joelbutcher/billing-laravel`](https://github.com/joelbutcher/billing-laravel) is the Laravel adapter for
this package. It is in beta, and each `0.N` release works with `joelbutcher/billing` `^0.N`. This package
stays framework-free: Laravel code lives in the adapter, never here.

It provides:

- migrations for the event store, saga state, the effect outbox, deadlines and idempotency keys;
- database-backed `ProcessStateStore`, `DeadlineScheduler` and `IdempotencyGuard`;
- a queued process runner and effect applier;
- a service provider that binds the ports, with saga windows read from config;
- read models and webhook ingestion;
- test helpers for Laravel applications.

Its [README](https://github.com/joelbutcher/billing-laravel#readme) covers installing and configuring it.

The rest of this page is for wiring the core into a Laravel application **yourself**, without the adapter.
It covers only what is specific to Laravel; the contracts themselves are explained in
[integration.md](integration.md), and you should read that first.

---

## Install

```bash
composer require joelbutcher/billing:^0.1
composer require eventsauce/message-repository-for-illuminate
```

The second package is EventSauce's own database-backed `MessageRepository` for Illuminate, which saves
you writing an event store. There is no service provider to register and nothing to publish; the
provider below is one you write.

A suggested layout:

```
app/Billing/
├── BillingServiceProvider.php
├── Ports/              UlidGenerator, DatabaseIdempotencyGuard, DatabaseDeadlineScheduler
├── Messaging/          CorrelationDecorator, CorrelationContext, QueueProcessRunner
├── Process/            SagaFactory, DatabaseProcessStateStore, ProcessRunner, EffectApplier, jobs
├── Repositories/       one per context
├── Gateways/           one adapter per provider capability, plus a translator per provider
└── Projections/        ObligationTargets, AvailableBalances, PaymentsByReference
```

---

## Migrations

```php
Schema::create('billing_events', function (Blueprint $table): void {
    $table->id();
    $table->string('event_id')->unique();
    $table->string('aggregate_root_id');
    $table->unsignedInteger('version');
    $table->json('payload');

    $table->unique(['aggregate_root_id', 'version']);   // two writers cannot both append version N
});

Schema::create('billing_idempotency_keys', function (Blueprint $table): void {
    $table->string('key')->primary();                    // the atomic claim lives on this constraint
    $table->timestamp('claimed_at');
});

Schema::create('billing_deadlines', function (Blueprint $table): void {
    $table->string('deadline_id')->primary();
    $table->string('process_type');                      // where to deliver the firing
    $table->string('tenant_id');
    $table->string('correlation_id');
    $table->timestamp('fires_at')->index();
    $table->timestamp('fired_at')->nullable();
});

Schema::create('billing_processes', function (Blueprint $table): void {
    $table->string('process_key')->primary();            // ProcessStateKey::key()
    $table->string('process_type');
    $table->string('tenant_id');
    $table->string('correlation_id');
    $table->string('scope')->nullable();
    $table->unsignedInteger('version');                  // the compare-and-set column
    $table->json('state');
    $table->boolean('is_complete')->default(false);
    $table->timestamps();

    $table->index(['process_type', 'tenant_id', 'correlation_id']);   // workflow-wide routing
});

Schema::create('billing_process_effects', function (Blueprint $table): void {
    $table->id();                                        // insertion order = decision order
    $table->string('effect_key')->unique();              // EffectKey
    $table->string('process_key')->index();
    $table->json('effect');
    $table->timestamp('applied_at')->nullable();

    $table->index(['applied_at', 'id']);                 // the outbox drain
});
```

Two constraints carry the guarantees: the primary key on `billing_idempotency_keys.key` is what makes a
claim atomic, and the unique index on `billing_process_effects.effect_key` is what absorbs a reaction
that is committed twice after a crash.

---

## The service provider

```php
namespace App\Billing;

use Brick\DateTime\Duration;
use EventSauce\EventSourcing\DefaultHeadersDecorator;
use EventSauce\EventSourcing\ClassNameInflector;
use EventSauce\EventSourcing\MessageDecorator;
use EventSauce\EventSourcing\MessageDecoratorChain;
use EventSauce\EventSourcing\MessageDispatcher;
use EventSauce\EventSourcing\MessageRepository;
use EventSauce\EventSourcing\Serialization\ConstructingMessageSerializer;
use EventSauce\EventSourcing\Serialization\MessageSerializer;
use EventSauce\EventSourcing\SynchronousMessageDispatcher;
use EventSauce\IdEncoding\StringIdEncoder;
use EventSauce\MessageRepository\IlluminateMessageRepository\IlluminateMessageRepository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\ServiceProvider;
use JoelButcher\Billing\Contracts\Ledger\ChartOfAccounts;
use JoelButcher\Billing\Contracts\Ledger\PlacementPolicy;
use JoelButcher\Billing\Contracts\Ordering\OrderRepository;
use JoelButcher\Billing\Contracts\Ports\DeadlineScheduler;
use JoelButcher\Billing\Contracts\Ports\IdempotencyGuard;
use JoelButcher\Billing\Contracts\Ports\IdGenerator;
use JoelButcher\Billing\Contracts\Process\ObligationTargetResolver;
use JoelButcher\Billing\Contracts\Process\ProcessStateStore;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\DefaultPlacementPolicy;
use JoelButcher\Billing\Core\Ledger\PostingPolicies;
use JoelButcher\Billing\Core\Process\OrderSettlementProcess;
use JoelButcher\Billing\Infra\Shared\BillingClassNames;
use JoelButcher\Billing\Infra\Shared\CausationContext;
use JoelButcher\Billing\Infra\Shared\CausationMessageDecorator;
use JoelButcher\Billing\Infra\Shared\EventIdMessageDecorator;
use JoelButcher\Billing\Infra\Shared\TenantMessageDecorator;
use Psr\Clock\ClockInterface;
// ...plus the ten *Process classes

final class BillingServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Simple ports
        // Reads Laravel's Date factory, so time-travel test helpers and Date::use() both apply.
        $this->app->singleton(ClockInterface::class, CarbonClock::class);
        $this->app->singleton(IdGenerator::class, UlidGenerator::class);
        $this->app->singleton(IdempotencyGuard::class, DatabaseIdempotencyGuard::class);
        $this->app->singleton(DeadlineScheduler::class, DatabaseDeadlineScheduler::class);
        $this->app->singleton(TenantId::class, static fn (): TenantId => TenantId::single());

        // Saga state and facts
        $this->app->singleton(SagaFactory::class, fn (): SagaFactory => $this->sagas());
        $this->app->singleton(ProcessStateStore::class, DatabaseProcessStateStore::class);
        $this->app->singleton(ObligationTargetResolver::class, Projections\ObligationTargets::class);

        // Event sourcing: ONE inflector names every class that reaches stored messages
        $this->app->singleton(ClassNameInflector::class, static fn (): ClassNameInflector => BillingClassNames::inflector());

        $this->app->singleton(MessageSerializer::class, fn (): MessageSerializer => new ConstructingMessageSerializer(
            $this->app->make(ClassNameInflector::class),
        ));

        $this->app->singleton(CausationContext::class);   // ONE instance: the decorator and the applier share it

        $this->app->singleton(MessageDecorator::class, fn (): MessageDecorator => new MessageDecoratorChain(
            new DefaultHeadersDecorator(
                inflector: $this->app->make(ClassNameInflector::class),
                clock: $this->app->make(ClockInterface::class),
            ),
            new EventIdMessageDecorator($this->app->make(IdGenerator::class)),
            new TenantMessageDecorator($this->app->make(TenantId::class)),
            new CausationMessageDecorator($this->app->make(CausationContext::class)),
            $this->app->make(CorrelationDecorator::class),
        ));

        $this->app->singleton(MessageRepository::class, fn (): MessageRepository => new IlluminateMessageRepository(
            connection: $this->app->make(ConnectionInterface::class),
            tableName: 'billing_events',
            serializer: $this->app->make(MessageSerializer::class),
            aggregateRootIdEncoder: new StringIdEncoder(),   // ids here are strings, not UUIDs
            eventIdEncoder: new StringIdEncoder(),
        ));

        $this->app->singleton(MessageDispatcher::class, fn (): MessageDispatcher => new SynchronousMessageDispatcher(
            $this->app->make(QueueProcessRunner::class),     // sagas
            $this->app->make(QueueProjections::class),       // read models
        ));

        // One repository per context, each taking (MessageRepository, MessageDispatcher, MessageDecorator, ClassNameInflector)
        $this->app->singleton(OrderRepository::class, Repositories\EventStoreOrderRepository::class);
        // ...PaymentRepository, RefundRepository, AllocationRepository, CustomerBalanceRepository,
        //    LedgerRepository, LenderAdvanceRepository, SettlementRepository

        // Ledger
        $this->app->singleton(ChartOfAccounts::class, DefaultChartOfAccounts::class);
        $this->app->singleton(PlacementPolicy::class, DefaultPlacementPolicy::class);
        $this->app->singleton(PostingPolicies::class, static fn (): PostingPolicies => PostingPolicies::default());
    }

    private function sagas(): SagaFactory
    {
        $days = static fn (string $key): Duration => Duration::ofDays((int) config("billing.windows.{$key}"));

        // [class, build] for each saga; see integration.md § Building the sagas. The state to save
        // comes from each saga's state(), so no definition needs to say how to take it.
        return new SagaFactory(
            new SagaDefinition(OrderSettlementProcess::class, static fn (?object $s) => new OrderSettlementProcess($days('payment'), $s)),
            new SagaDefinition(AuthCaptureProcess::class, static fn (?object $s) => new AuthCaptureProcess($days('authorization'), $s)),
            new SagaDefinition(DirectDebitCollectionProcess::class, static fn (?object $s) => new DirectDebitCollectionProcess($days('direct_debit_confirmation'), $s)),
            new SagaDefinition(ChargebackProcess::class, static fn (?object $s) => new ChargebackProcess($days('chargeback_evidence'), $s)),
            new SagaDefinition(RefundProcess::class, static fn (?object $s) => new RefundProcess($days('refund_gateway'), $s)),
            new SagaDefinition(LenderAdvanceProcess::class, static fn (?object $s) => new LenderAdvanceProcess($s)),
            new SagaDefinition(LenderAdvanceReturnProcess::class, static fn (?object $s) => new LenderAdvanceReturnProcess($s)),
            new SagaDefinition(SettlementReconciliationProcess::class, static fn (?object $s) => new SettlementReconciliationProcess($s)),
        );
    }
}
```

The windows come from a config file of your own. Set each from your provider or scheme (the
authorization window is your card provider's hold period, and so on):

```php
// config/billing.php
return [
    'windows' => [                      // days
        'payment'                   => 7,
        'authorization'             => 7,
        'direct_debit_confirmation' => 5,
        'chargeback_evidence'       => 10,
        'refund_gateway'            => 5,
    ],
];
```

`SagaFactory`, `SagaDefinition` and the runner are the classes from
[integration.md](integration.md#building-the-sagas); nothing about them is Laravel-specific. The
repositories take the bound `ClassNameInflector` as their fourth argument and pass it to EventSauce as
the aggregate-type inflector, as [integration.md § Aggregate repositories](integration.md#aggregate-repositories)
explains.

Multi-tenant applications bind `TenantId` per request with `$this->app->scoped(...)` instead of
`TenantId::single()`. Queued jobs lose the request, so carry the tenant on the job and rebind it before
doing any work. `TenantMessageDecorator` throws if a message already carries a different tenant, which
catches a wrongly bound job at the write.

### The simple ports

The clock is a PSR-20 `Psr\Clock\ClockInterface` that reads Laravel's `Date` facade. `$this->travelTo()`
and `$this->travel(8)->days()` then move every timestamp in a test, and a factory configured with
`Date::use()` applies to billing as it does to the rest of the app. The provider gives the same clock to
`DefaultHeadersDecorator`. Read an `Instant` from it with `Core\Shared\Instants::now($clock)`.

```php
use Illuminate\Support\Facades\Date;
use Psr\Clock\ClockInterface;

final readonly class CarbonClock implements ClockInterface
{
    public function now(): DateTimeImmutable
    {
        return Date::now()->toImmutable();
    }
}

final readonly class UlidGenerator implements IdGenerator
{
    public function ulid(): string
    {
        return (string) Str::ulid();
    }
}

final readonly class DatabaseIdempotencyGuard implements IdempotencyGuard
{
    public function __construct(private ConnectionInterface $db, private ClockInterface $clock) {}

    public function claim(IdempotencyKey $key): bool
    {
        // One statement, and the primary key decides the winner.
        return $this->db->table('billing_idempotency_keys')->insertOrIgnore([
            'key'        => $key->toString(),
            'claimed_at' => $this->clock->now()->format('Y-m-d H:i:s'),
        ]) === 1;
    }
}
```

### Correlation

Nothing in the core stamps `correlation_id`. Seed one per unit of work (a request, a job, a webhook) in a
small request-scoped `CorrelationContext` of your own, and let a decorator copy it onto every message:

```php
final readonly class CorrelationDecorator implements MessageDecorator
{
    public function __construct(private CorrelationContext $context) {}

    public function decorate(Message $message): Message
    {
        return $message->header(MessageHeaders::CORRELATION_ID) === null
            ? $message->withHeader(MessageHeaders::CORRELATION_ID, $this->context->current())
            : $message;
    }
}
```

Middleware is the natural place to seed it, for example from an `X-Correlation-Id` header or a fresh
ULID. Queued jobs should carry the correlation id and restore it, as with the tenant.

---

## The process state store

The contract and its two halves are in [integration.md § ProcessStateStore](integration.md#processstatestore).
In Laravel, the write looks like this:

```php
public function save(ProcessStateKey $key, ProcessManager $process, int $expectedVersion, ProcessReaction $reaction): Result
{
    return $this->db->transaction(function () use ($key, $process, $expectedVersion, $reaction): Result {
        $row = [
            'version'     => $expectedVersion + 1,
            'state'       => json_encode($this->mapper->toArray($process->state()), JSON_THROW_ON_ERROR),
            'is_complete' => $process->isComplete(),
            'updated_at'  => now(),
        ];

        $written = $expectedVersion === self::NEW_PROCESS
            ? $this->db->table('billing_processes')->insertOrIgnore($row + [
                'process_key'    => $key->key(),
                'process_type'   => $key->type->toString(),
                'tenant_id'      => $key->tenant->toString(),
                'correlation_id' => $key->correlation->toString(),
                'scope'          => $key->scope->unwrapOr(null),
                'created_at'     => now(),
            ])
            : $this->db->table('billing_processes')
                ->where('process_key', $key->key())
                ->where('version', $expectedVersion)    // the compare-and-set
                ->update($row);

        if ($written !== 1) {
            return Err(new ConcurrentProcessModification($key, $expectedVersion, $this->versionOf($key)));
        }

        $effects = [];

        foreach ($reaction->effects() as $effect) {
            $effects[] = [
                'effect_key'  => $effect->key->value,
                'process_key' => $key->key(),
                'effect'      => $this->effects->serialize($effect->effect),
            ];
        }

        if ($effects !== []) {
            $this->db->table('billing_process_effects')->insertOrIgnore($effects);
        }

        return Ok(new SavedProcess($key, $expectedVersion + 1));
    });
}
```

`load()` reads the row and rebuilds the saga with
`$sagas->restore(ProcessType::fromString($row->process_type), $mapper->fromArray(...))`, and `save()` stores
`$process->state()`. Add a `scopesIn(ProcessStateKey $workflow)` query over the composite index for
workflow-wide routing.

Three details are easy to get wrong:

- **Write effects with `insertOrIgnore`, not `upsert`.** An existing key means the reaction was already
  committed, and the existing row must be left alone; overwriting it could clear an `applied_at` and
  apply the effect again. Note that `upsert($rows, ['effect_key'], [])` does not mean "ignore": with an
  empty update list Laravel performs a plain insert, which fails on the unique index on exactly the
  crash-recovery path the outbox exists for.
- **Create with `insertOrIgnore` too.** Two workers can both see no process; the loser must get a
  `ConcurrentProcessModification`, not an integrity-constraint exception.
- **`is_complete` is for pruning only.** Never route on it; the saga's own `isComplete()` is the
  authority. An `order_settlement` row becomes prunable when the order is completed, refunded, expired
  or cancelled, not when it is paid: the saga keeps following payments for a paid order in case
  funding is reversed.

---

## Running sagas on the queue

Register a consumer on the dispatcher that queues the work after the transaction that recorded the event
commits:

```php
final readonly class QueueProcessRunner implements MessageConsumer
{
    public function __construct(private MessageSerializer $serializer) {}

    public function handle(Message $message): void
    {
        RunProcesses::dispatch($this->serializer->serializeMessage($message))->afterCommit();
    }
}

final class RunProcesses implements ShouldQueue
{
    use Queueable;

    /** @param array<string, mixed> $message a serialized EventSauce message */
    public function __construct(public array $message) {}

    public function handle(ProcessRunner $runner, MessageSerializer $serializer): void
    {
        $runner->handle($serializer->unserializePayload($this->message));
        ApplyEffects::dispatch();
    }

    /** Serialise work on one workflow, so compare-and-set clashes stay rare. */
    public function middleware(): array
    {
        return [new WithoutOverlapping($this->message['headers'][MessageHeaders::CORRELATION_ID])->releaseAfter(5)];
    }
}
```

`afterCommit()` matters: a worker must never try to advance a saga with a message that was rolled back.
The runner is the one from [integration.md § The process runner](integration.md#the-process-runner),
constructed by the container with the `SagaFactory`, so the list of sagas and their windows live in
one place.

With a database store, `save()` has already written the effects to `billing_process_effects` in the same
transaction as the state. So give the runner an applier whose `apply()` does nothing, and let a job drain
the outbox instead:

```php
final class ApplyEffects implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public function handle(ConnectionInterface $db, EffectApplier $applier, EffectSerializer $effects): void
    {
        $pending = $db->table('billing_process_effects')
            ->whereNull('applied_at')
            ->orderBy('id')                 // decision order
            ->limit(200)
            ->get();

        foreach ($pending as $row) {
            $applier->applyOne($effects->unserialize($row->effect));   // commands inside CausationContext::within()

            $db->table('billing_process_effects')->where('id', $row->id)->update(['applied_at' => now()]);
        }
    }
}
```

`applyOne()` is the body of the loop in [integration.md § Applying effects](integration.md#applying-effects):
an `AddressedCommand` goes to your command handler (inside `CausationContext::within()` when it carries a
causation), a deadline instruction goes to the scheduler, and anything else is a notification for
Laravel's event dispatcher.

---

## Deadlines

Queue delays cannot be cancelled, and sagas cancel deadlines all the time, so use a table and the
scheduler. `DatabaseDeadlineScheduler::schedule()` upserts a row keyed on the deadline id (re-arming
replaces it), and `cancel()` deletes an unfired row. Store the process type, tenant and correlation from
the `ScheduleDeadline` beside it.

```php
final class FireDueDeadlines extends Command
{
    protected $signature = 'billing:fire-deadlines';

    public function handle(ConnectionInterface $db, ClockInterface $clock, ProcessRunner $runner): void
    {
        $now = $clock->now()->format('Y-m-d H:i:s');

        foreach ($db->table('billing_deadlines')->whereNull('fired_at')->where('fires_at', '<=', $now)->limit(500)->get() as $row) {
            // Claim the row first, so two workers cannot both fire it.
            $claimed = $db->table('billing_deadlines')
                ->where('deadline_id', $row->deadline_id)
                ->whereNull('fired_at')
                ->update(['fired_at' => $now]);

            if ($claimed === 1) {
                $runner->handle($this->firingMessage($row));   // see integration.md § DeadlineScheduler
            }
        }

        ApplyEffects::dispatch();
    }
}
```

```php
// routes/console.php
Schedule::command('billing:fire-deadlines')->everyMinute()->withoutOverlapping();
```

The firing goes back through the runner to the saga, never straight to an aggregate. One-minute
granularity is fine for the windows the core times, which are measured in days.

---

## Webhooks

Verify the signature in the controller, translate in the translator, and let the translator own
idempotency:

```php
final class GatewayWebhookController
{
    public function __invoke(Request $request, string $provider, Translators $translators, CommandBus $commands, ClockInterface $clock): Response
    {
        $translator = $translators->for(Provider::fromString($provider));
        $translator->verifySignature($request);            // yours; never inside translate()

        $event = new RawGatewayEvent(
            provider:   Provider::fromString($provider),
            eventId:    $request->string('id')->toString(),
            type:       $request->string('type')->toString(),
            payload:    $request->all(),
            receivedAt: Instants::now($clock),
        );

        foreach ($translator->translate($event) as $command) {
            $commands->dispatch($command);
        }

        return response()->noContent();
    }
}
```

Return a 2xx once the event is accepted. Providers retry anything else, and the translator's idempotency
claim makes a retry harmless. Exclude the route from CSRF protection and rate-limit it separately.
[integration.md § Translating webhooks](integration.md#translating-webhooks) shows a translator.

---

## Testing

Use the shipped fakes for the domain and Laravel's container to swap them in:

```php
protected function setUp(): void
{
    parent::setUp();

    $this->app->instance(ClockInterface::class, $this->clock = new FrozenClock(Instant::of(1_767_225_600)));
    $this->app->instance(IdGenerator::class, new SequentialIdGenerator());
    $this->app->instance(DeadlineScheduler::class, $this->deadlines = new InMemoryDeadlineScheduler());

    $this->app->instance(GatewayRegistry::class, new SimpleGatewayRegistry()->register(
        SupportsInstantCharge::class,
        $this->gateway = new FakeInstantChargeGateway(Provider::fromString('acme')),
    ));
}
```

Run queued jobs synchronously in feature tests (`QUEUE_CONNECTION=sync`) so a recorded event flows
through the runner and the applier inside the test. Test your `ProcessStateStore` and idempotency guard
against the real database, including under concurrency; see
[testing.md § Testing your adapter](testing.md#testing-your-adapter).

---

## Checklist

- [ ] Ports bound: a PSR-20 `ClockInterface` (`CarbonClock`), `IdGenerator`, `IdempotencyGuard`,
      `DeadlineScheduler`, `ProcessStateStore`, `ObligationTargetResolver`
- [ ] One `ClassNameInflector`, from `BillingClassNames::inflector()`, shared by the serializer,
      `DefaultHeadersDecorator` and every repository
- [ ] Decorators for time of recording, event id, tenant, causation and correlation, with **one shared**
      `CausationContext`
- [ ] `IlluminateMessageRepository` with string id encoders, and eight repositories over it
- [ ] A `SagaFactory` with every saga and its window from config
- [ ] `RunProcesses` dispatched `afterCommit()`, and an `ApplyEffects` drain
- [ ] `billing:fire-deadlines` scheduled with `withoutOverlapping()`
- [ ] Effects written with `insertOrIgnore`, applied in `id` order
- [ ] Tenant and correlation carried on, and restored in, every queued job
- [ ] Projections for obligation targets, available balances and payments by provider reference
