# Extending

Every extension point is an interface that the shipped implementations also use. You never need to
fork the package or subclass a concrete class.

- [Your own process manager](#your-own-process-manager)
- [A new gateway provider](#a-new-gateway-provider)
- [A custom chart of accounts](#a-custom-chart-of-accounts)
- [Custom posting policies](#custom-posting-policies)
- [Placement policies](#placement-policies)
- [A lender](#a-lender)
- [Things you should not do](#things-you-should-not-do)

Read [concepts.md](concepts.md) first. Most of the rules below exist because of the invariants it
describes.

---

## Your own process manager

`ProcessManager` is public so your own sagas can run beside the shipped nine with the same guarantees:
activate a service when an order is paid, start a contract once its deposit lands, tell a partner a
lender's advance arrived.

The example below asks your application to activate a service when an order is paid and to revoke it
when the order is fully refunded. It keeps everything it remembers in a small immutable state value and returns it from `state()`,
because your `ProcessStateStore` saves that value after every message and rebuilds the saga around it.

```php
namespace App\Billing\Process;

use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Process\FactRequest;
use JoelButcher\Billing\Contracts\Process\ProcessInput;
use JoelButcher\Billing\Contracts\Process\ProcessManager;
use JoelButcher\Billing\Contracts\Process\ProcessReaction;
use JoelButcher\Billing\Contracts\Process\ProcessRoute;
use JoelButcher\Billing\Contracts\Process\ProcessType;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedPaid;
use JoelButcher\Billing\Core\Ordering\Event\OrderMarkedRefunded;
use LogicException;
use Superscript\Monads\Option\Option;

use function Superscript\Monads\Option\None;

/** What the saga remembers. Your state store persists exactly this. */
final readonly class ActivateServiceState
{
    public function __construct(
        public ?OrderId $order = null,
        public bool $activated = false,
        public bool $revoked = false,
    ) {}

    public function activated(OrderId $order): self
    {
        return new self($order, true, $this->revoked);
    }

    public function revoked(): self
    {
        return new self($this->order, $this->activated, true);
    }
}

/** The notification your application subscribes to. */
final readonly class ServiceActivationRequested
{
    public function __construct(public OrderId $order) {}
}

final readonly class ServiceRevocationRequested
{
    public function __construct(public OrderId $order) {}
}

final class ActivateServiceProcess implements ProcessManager
{
    private ActivateServiceState $state;

    private ?ProcessReaction $reaction = null;

    public function __construct(?ActivateServiceState $state = null)
    {
        $this->state = $state ?? new ActivateServiceState();
    }

    public static function type(): ProcessType
    {
        // lower_snake_case, and permanent: this is the storage discriminator.
        return ProcessType::fromString('activate_service');
    }

    /** @return array<class-string, non-empty-string> */
    public static function correlateBy(): array
    {
        return [
            OrderMarkedPaid::class     => MessageHeaders::CORRELATION_ID,
            OrderMarkedRefunded::class => MessageHeaders::CORRELATION_ID,
        ];
    }

    public static function route(Message $message): ProcessRoute
    {
        $payload = $message->payload();

        // One instance per workflow, and nothing else is our business.
        return $payload instanceof OrderMarkedPaid || $payload instanceof OrderMarkedRefunded
            ? ProcessRoute::workflowItself()
            : ProcessRoute::none();
    }

    /** @return Option<FactRequest> */
    public function requires(Message $message): Option
    {
        return None();   // decides from the event alone
    }

    public function handle(ProcessInput $input): void
    {
        // Always start from an empty reaction keyed to THIS event.
        $this->reaction = $input->emptyReaction();
        $payload = $input->message->payload();

        match (true) {
            $payload instanceof OrderMarkedPaid => $this->activate($input),
            $payload instanceof OrderMarkedRefunded => $this->revoke(),
            default => null,
        };
    }

    public function reaction(): ProcessReaction
    {
        if ($this->reaction === null) {
            throw new LogicException('This process has not handled a message yet.');
        }

        return $this->reaction;
    }

    public function isComplete(): bool
    {
        return $this->state->revoked;
    }

    public function state(): ActivateServiceState
    {
        return $this->state;
    }

    private function activate(ProcessInput $input): void
    {
        // aggregateRootId() is nullable and untyped, so narrow it with instanceof.
        $order = $input->message->aggregateRootId();

        if ($this->state->activated || ! $order instanceof OrderId) {
            return;   // a redelivery, or not an order's event: change nothing
        }

        $this->state = $this->state->activated($order);
        $this->reaction = $this->reaction()->withNotification(new ServiceActivationRequested($order));
    }

    private function revoke(): void
    {
        if (! $this->state->activated || $this->state->revoked || $this->state->order === null) {
            return;
        }

        $this->state = $this->state->revoked();
        $this->reaction = $this->reaction()->withNotification(new ServiceRevocationRequested($this->state->order));
    }
}
```

Register it in your saga factory (see [integration.md § Building the sagas](integration.md#building-the-sagas)):

```php
new SagaDefinition(
    ActivateServiceProcess::class,
    static fn (?object $s) => new ActivateServiceProcess($s),
),
```

Your `ProcessStateStore` then persists `ActivateServiceState`, so give it a mapper like the shipped
sagas' state. In a test, `InMemoryProcessStateStore` makes the same round trip through `state()` and your
factory, so a field the saga keeps outside its state shows up as a forgotten one.

There is no auto-discovery. A saga missing from the factory never advances and nothing reports it, so
add it to your registration test ([testing.md](testing.md#saga-registration)).

You can test it exactly like a shipped saga, by calling `handle()` directly. See
[testing.md § Testing a process manager](testing.md#testing-a-process-manager).

### The rules your saga must follow

1. **`type()` is permanent.** It is the storage key for every instance. Renaming the PHP class is fine;
   changing this string orphans every stored process.
2. **Correlate from headers, never from payload fields.** Return `MessageHeaders::CORRELATION_ID` unless
   you have a specific reason not to. Your store partitions by tenant; the saga does not need to.
3. **Route honestly.** `workflowItself()` for a single instance, `scopes(...)` when the message names the
   instances it concerns, `everyScopeInWorkflow()` when it cannot (each instance must then check for
   itself), and `none()` for anything that is not your business.
4. **Start every `handle()` with `$input->emptyReaction()`.** It is keyed to the event being handled.
   Reusing an earlier reaction would let a redelivery replay a previous message's decisions.
5. **Query nothing, generate no ids, read no clock.** Facts arrive in `ProcessInput`. Ids come from
   `$input->derivedIdentity($purpose)`. Time comes from `$input->recordedAt()` or a timestamp in the
   payload. A clock read inside a handler moves a deadline every time a message is redelivered.
6. **Tolerate redelivery.** A message that changes nothing must leave an empty reaction. Guard on your
   own state, as `activate()` does above.
7. **Do not complete early.** `isComplete()` may return true only once everything the saga set in motion
   has been acknowledged. Completing as soon as you emit a command discards the state you would need to
   notice that the aggregate capped, rejected or never received it.
8. **Compensate; never roll back.** To undo something, emit a reversing command.
9. **Keep all memory in the value `state()` returns.** Your store persists only that, so anything else
   is forgotten on every restart. Make it immutable: a store may keep the very object you return.

### Emitting commands and deadlines

```php
use Brick\DateTime\Duration;
use JoelButcher\Billing\Contracts\Shared\DeadlineId;
use JoelButcher\Billing\Core\Ordering\Command\SuspendSettlement;

$this->reaction = $this->reaction()
    ->withCommand($orderId, new SuspendSettlement())
    ->withScheduledDeadline(
        DeadlineId::fromString($input->derivedIdentity('activation')),
        $input->recordedAt()->plus(Duration::ofHours(24)),
    );
```

The deadline comes back to your saga as a `Contracts\Process\DeadlineFired` message. Add
`DeadlineFired::class` to `correlateBy()`, and compare its `$deadline` with the id you stored before
acting, so a stale or duplicate firing changes nothing. To move a deadline, cancel the old one with
`withCancelledDeadline()` and schedule a new one under a new id.

Use `withCausedCommand()` when the facts your command produces cannot be told apart by their content
alone. Two equal reversals of the same charge look identical; only causation separates them:

```php
$causation = $input->derivedIdentity('reversal');

$this->reaction = $this->reaction()->withCausedCommand($allocationId, $command, $causation);
// Remember $causation in state, and accept only facts whose causation_id header matches it.
```

Your effect applier must stamp the causation id onto the resulting events (see
[integration.md § Applying effects](integration.md#applying-effects)). If it does not, a saga that
demands causation stalls instead of acting on money it cannot attribute. That is the intended failure.

### Asking for facts

```php
use JoelButcher\Billing\Contracts\Process\FactRequest;
use JoelButcher\Billing\Core\Financing\Event\LenderAdvanceFunded;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

/** @return Option<FactRequest> */
public function requires(Message $message): Option
{
    if (! $message->payload() instanceof LenderAdvanceFunded) {
        return None();
    }

    // Which orders THIS instance is tracking, from its own state.
    return Some(FactRequest::outstanding(...$this->state->orders));
}
```

Then check the answer before acting. Ask `ProcessFacts` with the same request: it returns `None` on any
mismatch, and `None` means move nothing.

```php
$this->requires($input->message)
    ->andThen(static fn (FactRequest $request): Option => $input->facts->answer($request))
    ->inspect(fn (array $targets) => $this->distribute($input, $targets));
```

---

## A new gateway provider

Write one class per capability the provider actually supports. Never write a single class that
implements every capability and throws from the ones it cannot do; capability routing exists so you
never need that shape.

| Capability | Use it for |
|---|---|
| `SupportsInstantCharge` | Charge now; the outcome arrives by webhook |
| `SupportsAuthorizeCapture` | Hold now, capture or void later |
| `SupportsIncrementalAuthorization` | Raise an existing hold |
| `SupportsAuthorizationReversal` | Release part of a hold without capturing it |
| `SupportsMandates` | Direct-debit collection against a mandate |
| `SupportsRecurring` | Merchant-initiated charges on a stored credential |
| `SupportsRefunds` | Refund a captured charge |
| `SupportsCustomerBalance` | A provider-held customer balance the core mirrors |

All live in `Contracts\Ports\Gateway` and extend `PaymentGateway`, which has one method,
`provider()`. Here is a direct-debit adapter for a fictional provider, Acme:

```php
namespace App\Billing\Gateways\Acme;

use JoelButcher\Billing\Contracts\Ports\Gateway\CollectionRequest;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayAck;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Ports\Gateway\SupportsMandates;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Shared\Instants;
use Psr\Clock\ClockInterface;
use Superscript\Monads\Result\Result;

use function Superscript\Monads\Option\Some;
use function Superscript\Monads\Result\Err;
use function Superscript\Monads\Result\Ok;

final readonly class AcmeMandates implements SupportsMandates
{
    public function __construct(private AcmeClient $acme, private ClockInterface $clock) {}

    public function provider(): Provider
    {
        return Provider::fromString('acme');
    }

    /** @return Result<GatewayAck, GatewayError> */
    public function collect(CollectionRequest $request): Result
    {
        try {
            $collection = $this->acme->collect(
                mandate:        $request->mandate->id,
                amountMinor:    $request->amount->getMinorAmount()->toInt(),
                idempotencyKey: $request->idempotencyKey->toString(),
            );
        } catch (AcmeApiException $e) {
            return Err(new GatewayError(
                provider:     $this->provider(),
                code:         'collection_failed',
                message:      $e->getMessage(),
                retryable:    $e->isTransient(),
                providerCode: Some($e->errorCode()),
            ));
        }

        return Ok(new GatewayAck(
            ref: new ExternalRef($this->provider(), 'collection', $collection->id),
            acknowledgedAt: Instants::now($this->clock),
        ));
    }
}
```

Then write a `GatewayEventTranslator` for its webhooks. That translator is the only place the
provider's payload shape may appear:
[integration.md § Translating webhooks](integration.md#translating-webhooks) shows one, and
[examples/06-webhook-translation.php](../examples/06-webhook-translation.php) runs one.

Register the adapter and the translator, and you are done. There is no core change and no `match` on
provider names anywhere in your domain code.

### When the core has no capability for something

If a provider can do something the core has no port for, the capability belongs in the core, so open an
issue or a pull request (see [contributing.md](contributing.md)). It should follow the existing shape:
extend `PaymentGateway`, name one coherent ability, take a request object, and return
`Result<GatewayAck, GatewayError>`.

---

## A custom chart of accounts

`ChartOfAccounts` maps accounting roles to your account codes. It has eighteen methods:

| Method | Role |
|---|---|
| `accountsReceivable()` | What customers owe |
| `gatewayClearing(Provider)` | Money a payment provider holds for you |
| `lenderClearing(Provider $lender)` | Money a lender owes you |
| `bank(string $ref)` | A bank account, named by `PayoutBankRouting` |
| `revenue()` | Income recognised at placement |
| `deferredRevenue()` | Income received but not yet earned |
| `revenueForCategory(string)` | Income split by product category |
| `gatewayFees(Provider)` | Processing fees |
| `disputeFees(Provider)` | Dispute fees, kept apart from processing fees |
| `customerBalance(string $residency)` | Stored customer credit, e.g. `internal` |
| `taxLiability(string $code)` | Tax owed under one tax code |
| `badDebt()` | Receivables written off |
| `waivers()` | Receivables the business chose not to collect |
| `goodwillCredits()` | Credit granted at your own cost |
| `creditNotes()` | Credit granted because a sale was overstated |
| `refunds()` | Money returned to customers |
| `chargebacks()` | Money taken back by disputes |
| `clawbacks()` | Commission or advances a lender takes back |
| `commissionIncome(Provider $counterparty)` | Commission earned, per counterparty |

Three implementations ship: `DefaultChartOfAccounts`; `AgencyChartOfAccounts` for an agent
collecting on behalf of a principal, on no particular holding basis; and `SegregatedAgencyChartOfAccounts`,
which adds `bankOn(HoldingBasis, ref)` so money held for customers, as a principal's agent and as the firm's
own sits in different bank accounts. The agency charts record what you configure; no
regime's segregation, calculation, reconciliation or timing rules are built in. See the README's
[Money held for others](../README.md#money-held-for-others) section and [guides/ledger.md](guides/ledger.md).

To map roles onto your own codes, implement the interface:

```php
use JoelButcher\Billing\Contracts\Ledger\ChartOfAccounts;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Ledger\Contracts\AccountReference;
use JoelButcher\Ledger\Contracts\AccountType;
use JoelButcher\Ledger\Core\AccountCode;

final readonly class NominalCodeChart implements ChartOfAccounts
{
    public function accountsReceivable(): AccountReference
    {
        return new AccountReference(AccountType::Asset, '1100');
    }

    public function gatewayClearing(Provider $provider): AccountReference
    {
        // AccountCode::dimensioned() builds "role:dimension" and refuses an empty dimension.
        return new AccountReference(AccountType::Asset, AccountCode::dimensioned('1200', $provider->value));
    }

    public function revenue(): AccountReference
    {
        return new AccountReference(AccountType::Income, '4000');
    }

    public function refunds(): AccountReference
    {
        return new AccountReference(AccountType::ContraIncome, '4900');
    }

    public function taxLiability(string $code): AccountReference
    {
        return new AccountReference(AccountType::Liability, AccountCode::dimensioned('2200', $code));
    }

    // ...and the other thirteen methods from the table above
}
```

Get each `AccountType` right: `Asset`, `Liability`, `Income`, `Expense` or `ContraIncome`. Posting
policies do not read it, but your reports will, and a refunds account typed as `Income` instead of
`ContraIncome` produces a plausible but wrong profit and loss.

Keep codes stable. Account codes are written into journal entries, and the ledger refuses a history that
opens the same code with two different types.

---

## Custom posting policies

A `PostingPolicy` turns one `Transaction` into one balanced `JournalEntry`:

```php
interface PostingPolicy
{
    public function post(Transaction $transaction, ChartOfAccounts $accounts): JournalEntry;
}
```

```php
use JoelButcher\Billing\Contracts\Ledger\ChartOfAccounts;
use JoelButcher\Billing\Contracts\Ledger\PostingPolicy;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalLine;
use JoelButcher\Ledger\Contracts\JournalSource;
use Psl\Collection\Vector;

final readonly class FeesToBankPostingPolicy implements PostingPolicy
{
    public function post(Transaction $transaction, ChartOfAccounts $accounts): JournalEntry
    {
        $provider = $transaction->externalRef->provider;

        return JournalEntry::of(
            JournalSource::fromTransaction($transaction->id),
            $transaction->occurredAt,
            new Vector([
                JournalLine::debit($accounts->gatewayFees($provider), $transaction->money),
                JournalLine::credit($accounts->bank('operating'), $transaction->money),
            ]),
        );
    }
}
```

`JournalEntry::of()` sums debits and credits per currency and throws `UnbalancedJournalEntry` if they
differ, so an unbalanced policy fails the first time it runs, in a test, not in your accounts.
`JournalLine` amounts must be strictly positive; the side carries the direction, not the sign.

### Overriding one transaction type

A transaction's `$type` is an object (`Charge`, `Fee`, `Refund` and the rest, under
`Contracts\Ledger\TransactionTypes`), and each type declares the pair of accounts it moves money between.
`DefaultPostingPolicy` posts every type by asking the type, so there is no table to edit. Instead,
`PostingPolicies` dispatches on the type and lets you replace the rule for one type:

```php
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Fee;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\FeeReversal;
use JoelButcher\Billing\Core\Ledger\PostingPolicies;

$policies = PostingPolicies::default()
    ->override(new Fee(), new FeesToBankPostingPolicy())
    ->override(new FeeReversal(), new FeeReversalsFromBankPostingPolicy());

$entry = $policies->post($transaction, $accounts);
```

Overrides are matched by the type's wire name. A reversed movement is a type of its own: `FeeReversal`
for a fee the provider hands back, `PayoutReversal` for a negative payout, `ChargebackReversal` for a
dispute you won. Overriding `Fee` leaves `FeeReversal` on the default rule, so if you move where fees
post, override both, or a returned fee is credited to an account its fee was never debited from.

`PostingPolicies::withFallback($policy)` starts from your own catch-all instead of the default.
`policyFor($type)` tells you which policy a type resolves to.

Five shipped types, `Refund`, `RefundToBalance`, `RefundToLender`, `CreditNote` and `PriceReduction`,
implement `ReversesSupply`, and two, `AdditionalCharge` and `RefundReversal`, implement `RecordsSupply`. Only a type that
implements one of them may carry a per-code tax breakdown (`Transaction::$taxes`); the constructor
refuses a breakdown on any other type. `DefaultPostingPolicy` splits such a transaction's income side
into the net and each code's tax: debited to `taxLiability($code)` for a reversal, credited for a charge.
A policy you register for one of these types must post the breakdown too, or the tax the refund or
credit note should relieve stays owed, and the tax a charge raises is never owed at all.

### Adding your own transaction types

When none of the shipped types describes a movement, add a type of your own rather than posting a
hand-built entry with `recordEntry()`. A `Transaction` keeps its provenance and external reference, so
the ledger can tell you where the money came from and settlement can match it against a provider's
report line. A bare entry keeps neither.

A type is a small stateless class that declares the two accounts it moves money between. Its wire name
must start with `x_`:

```php
use JoelButcher\Billing\Contracts\Ledger\PostingContext;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Ledger\Contracts\AccountPair;
use JoelButcher\Ledger\Contracts\Direction;

/** Part of a lender's advance handed back with the sale standing, booked against revenue. */
final readonly class LenderIncentive implements TransactionType
{
    public function wireName(): string
    {
        return 'x_lender_incentive';
    }

    public function direction(): Direction
    {
        return Direction::Forward;
    }

    public function forwardPair(PostingContext $context): AccountPair
    {
        // Dr revenue / Cr lender_clearing:{the reference's provider}
        return new AccountPair($context->chart->revenue(), $context->lenderClearing());
    }
}
```

Register it once at boot, before anything records or replays a transaction of that type. Replaying
means the Settlement streams as well as the ledger's: `billing.settlement.discrepancy_detected` stores the whole
`Transaction` it is about, so a settlement whose discrepancy carries one of your types fails to replay
until the type is registered:

```php
use JoelButcher\Billing\Core\Ledger\TransactionTypeNames;

TransactionTypeNames::register(new LenderIncentive());
```

Billing's own types need no call. Composer's autoloader runs `bootstrap/ledger.php`, which registers
them, the first time anything loads the ledger's `TransactionTypeRegistry`, as one package, `BillingTransactionTypes`, together with
the four retired names and `BillingTransactionCodec`, the codec that stores billing's facts. A type you
pass to `TransactionTypeNames::register()` joins the same registry as an application type and is stored
through the same codec.

Then build a `Transaction` of it, post it and record it like any other:

```php
$incentive = new Transaction(
    TransactionId::fromString('txn_' . $ids->ulid()),
    new LenderIncentive(),
    Money::of('150.00', 'GBP'),
    new ExternalRef(Provider::fromString('acme_lender'), 'incentive', 'INC-0042'),
    new Provenance(ProvenanceType::Manual, 'INC-0042'),
    $statedAt,
);

$ledger->recordTransaction($incentive, PostingPolicies::default()->post($incentive, $chart))
    ->expect('the period is open');
```

The rules:

- **The prefix is yours.** The core never ships a name that starts with `x_`
  (`TransactionTypeNames::RESERVED_PREFIX`), so no name you choose can collide with one it ships now or
  adds later. A name without the prefix, or one that is not lower_snake_case after it, is refused with
  `Psl\Exception\InvariantViolationException`.
- **The name is permanent.** It is written into every `billing.ledger.transaction_recorded` event of that type. Never
  rename it, and keep registering the type for as long as any stored fact carries it, or that stream
  will not replay.
- **`register()` only adds.** Calling it again with types already registered changes nothing, so a boot
  that runs twice in one process is harmless. A name already held by another class, or a class already
  registered under another name, is refused with `InvariantViolationException`.
- **To carry tax, implement `ReversesSupply` or `RecordsSupply`** instead of `TransactionType`.
  `ReversesSupply` is for a type that undoes part of a taxable sale: the default posting relieves exactly
  the tax you put on the transaction. `RecordsSupply` is for one that adds to a sale: the default posting
  raises it, and every code must be zero or positive. A type cannot implement both: the registry refuses it,
  naming its wire name, because the two markers put the tax on opposite sides of the entry.
- **Posting works as for a shipped type.** `DefaultPostingPolicy` asks the type for its pair, and you can
  override it with `PostingPolicies::override()` like any other.
- **Nothing in the core reacts to it.** No aggregate produces it, no saga follows it and no running total
  counts it. An incentive recorded this way does not count towards a lender advance's cap or reverse any
  allocation. If you need that, record a clawback and override its posting instead.

If you need different accounting for an existing kind of movement, override its posting policy as shown
above rather than adding a type. [reference/transaction-types.md](reference/transaction-types.md) lists
every type and its default posting. `PrincipalRemittance` posts only against the agency chart; on any other
chart it throws `UnsupportedTransactionType`.

---

## Placement policies

A `PlacementPolicy` decides what to post when an order is placed, before any money has moved:

```php
interface PlacementPolicy
{
    /** @return Option<JournalEntry> */
    public function postPlacement(
        JournalSource $source,
        Instant $occurredAt,
        OrderTotals $totals,
        ChartOfAccounts $accounts,
    ): Option;
}
```

It receives the order's `OrderTotals` (the amount due plus a `TaxTotal` per tax code) because the two
halves of a placement are treated differently: the net is income, recognised whenever your policy says
it is earned, and the tax is a liability from the moment of supply. It returns `None` when the placement
moved nothing that can be posted, such as a corrective document whose charge and credit cancel exactly.

`DefaultPlacementPolicy` recognises the net as revenue at placement. `DeferredRevenuePlacementPolicy`
posts it to deferred revenue instead, for anything earned over time such as an annual plan or a
subscription term. Releasing deferred revenue into income later is yours to post.

To recognise revenue somewhere else, reuse `Core\Ledger\PlacementEntry`, which builds the standard
entry (receivable, net, tax per code) against whatever recognition account you give it:

```php
use Brick\DateTime\Instant;
use JoelButcher\Billing\Contracts\Ledger\ChartOfAccounts;
use JoelButcher\Billing\Contracts\Ledger\PlacementPolicy;
use JoelButcher\Billing\Contracts\Ordering\OrderTotals;
use JoelButcher\Billing\Core\Ledger\PlacementEntry;
use JoelButcher\Ledger\Contracts\JournalSource;
use Superscript\Monads\Option\Option;

final readonly class CategoryRevenuePlacementPolicy implements PlacementPolicy
{
    /** @param non-empty-string $category */
    public function __construct(private string $category) {}

    public function postPlacement(
        JournalSource $source,
        Instant $occurredAt,
        OrderTotals $totals,
        ChartOfAccounts $accounts,
    ): Option {
        return PlacementEntry::of($source, $occurredAt, $totals, $accounts, $accounts->revenueForCategory($this->category));
    }
}
```

A policy only sees totals, not lines. If you need to split one order's revenue across several categories,
build the entry yourself from your own order data with `JournalEntry::of()`. Keep the tax credited to
`taxLiability($code)` per code, never to revenue, and make the lines balance or `JournalEntry::of()`
refuses them.

See [guides/ledger.md](guides/ledger.md) for how placement entries are recorded and how corrective
documents interact with them.

---

## A lender

The core has no lender port: a lender is a webhook source like a gateway, and your translator turns
what it reports into lender-advance commands. Let its agreement events (an approval, a signature, a
withdrawal) reach your own agreement workflow first, which decides what each one means; only the
money facts become core commands. Implement `GatewayEventTranslator` for it:

```php
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayEventTranslator;
use JoelButcher\Billing\Contracts\Ports\Gateway\RawGatewayEvent;
use JoelButcher\Billing\Contracts\Ports\IdGenerator;
use JoelButcher\Billing\Contracts\Ports\IdempotencyGuard;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\IdempotencyKey;
use JoelButcher\Billing\Core\Financing\Command\FundLenderAdvance;
use JoelButcher\Billing\Core\Financing\Command\RecordLenderCommission;
use JoelButcher\Ledger\Contracts\TransactionId;

final readonly class AcmeLenderTranslator implements GatewayEventTranslator
{
    public function __construct(
        private IdempotencyGuard $guard,
        private AdvanceLookup $advances,   // yours: the lender's agreement reference => advance id and orders
        private IdGenerator $ids,
    ) {}

    /** @return iterable<AddressedCommand> */
    public function translate(RawGatewayEvent $event): iterable
    {
        // Agreement events (an approval, a signature, a withdrawal) go to your workflow, not to the core.
        if (! in_array($event->type, ['advance.paid', 'commission.paid'], true)) {
            return [];
        }

        if (! $this->guard->claim(IdempotencyKey::fromString("acme_lender:{$event->eventId}"))) {
            return [];
        }

        $agreement = $this->advances->forAgreement($event->payload['agreement_id']);
        $amount = Money::of($event->payload['amount'], $event->payload['currency']);
        $transactionId = TransactionId::fromString('txn_' . $this->ids->ulid());

        $command = match ($event->type) {
            'advance.paid' => new FundLenderAdvance(
                $agreement->advanceId,
                $event->provider,
                $agreement->orderIds,
                $amount,
                new ExternalRef($event->provider, 'advance', $event->payload['advance_id']),
                $transactionId,
                $event->receivedAt,
            ),
            'commission.paid' => new RecordLenderCommission(
                $agreement->advanceId,
                $transactionId,
                $amount,
                new ExternalRef($event->provider, 'commission', $event->payload['commission_id']),
                $event->receivedAt,
            ),
        };

        return [AddressedCommand::of($agreement->advanceId, $command)];
    }
}
```

Your command handler applies `FundLenderAdvance` with `LenderAdvance::fund()` and every other
lender-advance command with the method of the same name on the retrieved advance. The advance refuses a
reference from any provider but its lender, so build every `ExternalRef` from `$event->provider`.

[guides/financing.md](guides/financing.md) maps each lender event onto the core.

---

## Things you should not do

Each of these is possible, and each breaks something the design depends on.

**Do not put `TenantId` in aggregate state or an event payload.** Tenancy travels only in the
`tenant_id` header. Put it in a payload as well and you have two sources of truth;
`TenantMessageDecorator` throws as soon as they disagree.

**Do not add query methods to a repository.** The contracts are narrow on purpose. A `findByCustomer()`
invites a saga to query an aggregate, which breaks handler purity and makes replay unsound. Build a
projection.

**Do not read a clock or generate an id inside a saga.** Deadlines would move on every redelivery, and
effect keys would stop being reproducible, which silently breaks your outbox's de-duplication.

**Do not change a serialized event name.** `billing.order.placed` is permanent. Renaming the PHP class is fine;
changing the string makes stored events unreadable. The same applies to `ProcessType` values,
transaction-type wire names and the other identifiers in [stability.md](stability.md).

**Do not branch on a provider name in domain code.** `Provider` exists for correlation and account
dimensions. If a flow needs to know what a provider can do, ask for a capability.

**Do not cap where the core refuses.** Applying £60 when £100 was requested moves a different amount of
money than the caller asked for, and a saga built on the request under-distributes the rest. If partial
application is the behaviour you want, cap in your own layer *before* calling the aggregate.

**Do not swallow a `ConcurrentProcessModification`.** Handle the message again from the state that won.
Merging two decisions, or dropping yours, loses or duplicates money movements.

**Do not apply effects out of order.** Iterate `effects()`. The per-kind accessors are for inspection;
applying from them can apply a replacement deadline before the cancellation of the one it replaces.

**If you write your own aggregate, do not throw after recording an event.** Check first, record last.
In EventSauce, `recordThat()` applies the event to state before buffering it, so an exception raised
afterwards leaves the aggregate already changed. If any caller catches that exception and persists
anyway, an event from a refused command is written into permanent history. When a fact must be recorded
whatever happens next, it is not a refusal: either split it into two commands, or record the fact and
report the problem as a value (a second event, or a `Result`) instead of throwing.
`CustomerBalance::ingestGatewayApplication()` is an example: the provider is authoritative,
so it records the provider's fact plus a discrepancy event alongside it rather than refusing. Test refusals with
`AggregateScenario::thenFailsWith()`, which also asserts that nothing was recorded (see
[testing.md](testing.md#the-scenario-dsl)).
