# Concepts

This page is the mental model you need before integrating. Most of it is a handful of rules. Each one
is here because getting it wrong is expensive: money recorded against the wrong thing, a tax liability
that never clears, or an event in permanent history that should never have been written.

If you only have five minutes, read these:

1. [An order is paid because funds were allocated to it](#paid-state-comes-from-allocation-not-from-payment),
   not because a payment succeeded.
2. [A gateway acknowledgement is not money](#a-gateway-acknowledgement-is-not-money). The outcome
   arrives later, by webhook.
3. [Process managers decide, you act](#process-managers-decide-you-act). You run the loop.
4. [Expected outcomes are values, wiring mistakes throw](#values-versus-exceptions).
5. [Some strings are permanent](#permanent-identifiers). Never rename an event.

---

- [Design principles](#design-principles)
- [The nine contexts](#the-nine-contexts)
- [Events are the record](#events-are-the-record)
- [Paid-state comes from allocation, not from payment](#paid-state-comes-from-allocation-not-from-payment)
- [Aggregates guard, policies decide](#aggregates-guard-policies-decide)
- [Refuse, or cap and report the excess](#refuse-or-cap-and-report-the-excess)
- [Process managers decide, you act](#process-managers-decide-you-act)
- [Values versus exceptions](#values-versus-exceptions)
- [A gateway acknowledgement is not money](#a-gateway-acknowledgement-is-not-money)
- [Tenancy and other message headers](#tenancy-and-other-message-headers)
- [Causation](#causation)
- [Permanent identifiers](#permanent-identifiers)
- [What you import from where](#what-you-import-from-where)
- [The ledger balances or refuses](#the-ledger-balances-or-refuses)

---

## Design principles

> The billing core provides the primitives and invariants necessary to represent, reconcile and
> execute financial operations. It validates monetary arithmetic, records consumer-supplied tax, and
> enforces consumer-configured financial constraints. It does not prescribe commercial policies,
> customer entitlements, or jurisdiction-specific business rules.

Four points follow from it. The second and third describe the direction the core is built towards;
each says what `v1.0` does today, so read that line as the contract.

1. **Tax.** The core records and reconciles tax you supply. It validates the arithmetic, but it never
   derives tax from a rate and never makes a jurisdiction-specific tax decision.
2. **Balances and money owed.** The core keeps stored value and money owed apart. A customer balance
   is stored value held for the customer and never goes below zero. Spending beyond it is permitted
   only on a balance that opts in, up to a limit you configure (an opted-in balance with no limit
   recorded is unlimited, and one that never opted in permits none), and the excess is recorded as
   money owed against the order, whose receivable stays the authoritative record of what is owed. The limit
   caps the total outstanding, never each obligation on its own. Where spending beyond stored value
   is permitted, you are responsible for configuring the limit and for ensuring that any credit
   extended complies with applicable consumer-credit regulations. Money owed is a financial state,
   not necessarily a credit product: the core constrains it without knowing whether it arose from an
   overdraft, settlement timing or another arrangement.
   *Today:* a customer balance refuses any overdraw. A balance that opts in to
   [settling what is owed from new credit](guides/customer-balance.md#settling-what-is-owed-from-new-credit)
   records what it cannot cover as a claim against the order, and settles that claim from later
   credit. A claim is an instruction to settle the order's receivable, not the receivable itself, and
   what a charged-back top-up leaves owed is recorded apart from claims. No limit can be configured
   yet, so an opted-in balance holds claims without limit, and an opted-in balance with no limit
   recorded keeps that meaning once limits exist. A balance that never opted in holds no claim.
3. **Payouts.** A payout is a generic financial operation, independent of the policy that decides who
   is entitled to one. You decide the entitlement; the core moves the money.
   *Today:* the only payout from a customer balance is `requestWithdrawal()`, which pays back to the
   card that funded the balance. A payout to any other destination is not supported.
4. **Commercial products.** Gift cards, coupons, store credit and point-of-sale finance are compositions of
   the core's primitives that you build. [Discounts and gift cards](guides/discounts-and-gift-cards.md)
   shows one.

## The nine contexts

The package is split into nine bounded contexts. Eight of them own one event-sourced aggregate each;
the ninth, Process, holds the sagas that coordinate the other eight.

| Context | Aggregate root | In one sentence | Guide |
|---|---|---|---|
| Ordering | `Order` | What the customer committed to, priced and frozen at placement. | [ordering](guides/ordering.md) |
| Payments | `Payment` | One attempt to collect money through one provider. | [payments](guides/payments.md) |
| Refunds | `Refund` | One reversal of a charge, from request to payout. | [refunds](guides/refunds.md) |
| Allocation | `Allocation` | Which funding paid which obligation. | [allocation](guides/allocation.md) |
| CustomerBalance | `CustomerBalance` | Stored credit the customer can spend. | [customer balance](guides/customer-balance.md) |
| Ledger | `Ledger` (from `joelbutcher/ledger`), `AgencyPlacement`, `PrincipalTerms` | The double-entry journal, and billing's charts, posting rules and agency bookings on top of it. | [ledger](guides/ledger.md) |
| Financing | `LenderAdvance`, `LenderStatement` | Money a third-party lender paid for one or more orders, and what goes back to it; a lender's statement checked against those facts. | [lender finance](guides/financing.md) |
| Settlement | `Settlement` | A provider payout report reconciled against known transactions. | [settlement](guides/settlement.md) |
| Process | *(nine sagas)* | The flows that span the contexts above. | [process managers](guides/process-managers.md) |

### How they relate

An order is the obligation. A payment is one attempt to fund it. Allocation links the two, and it is
allocation, not the payment, that makes an order paid:

```
  Order ────────────── obligation ──────────────┐
                                                ▼
  Payment ──── captured ────► Allocation ── allocates funding to the obligation
  CustomerBalance ── applied ────┤            │
  LenderAdvance ──── funded ─────┘            ├──► your handler marks the order paid / partially paid
                                              └──► ledger journal entries
  Refund ──── succeeded ────► reverses allocation ─► your handler marks the order refunded
  Settlement ── report ─────► matches charges ─────► fees, payouts, discrepancies
```

The contexts never call each other. Each aggregate records events; a saga or one of your handlers
reads those events and issues the next command. That is why the core can stay free of any bus,
database or framework: the wiring between contexts is a loop you own.

## Events are the record

Every aggregate is event-sourced with [EventSauce](https://eventsauce.io). A command method checks
that the change is allowed, then records an event. The aggregate's state is whatever replaying its
events produces, and nothing else.

```php
$order = Order::draft(new DraftOrder($orderId, $customerId, OrderOrigin::Checkout, Currency::of('GBP')));
$order->addLine($line);               // records billing.order.line_added
$order->place(Instants::now($clock)); // records billing.order.placed

$orders->persist($order);             // an EventSauce repository writes the new events
$again = $orders->retrieve($orderId); // and rebuilds the same state by replaying them
```

Time always comes from your PSR-20 clock, read with `Instants::now($clock)`, never from `Instant::now()`,
so tests can freeze it. (A
corrective document whose credits outweigh its charges also records `billing.order.netted_to_credit` when it is
placed; the [ordering guide](guides/ordering.md#corrective-documents-and-credit) explains when.)

Two consequences shape every flow in the package:

- **Nothing is deleted or edited.** A mistake is corrected by a new fact: a reversing journal entry,
  an allocation reversal, a refund. There is no rollback, only compensation.
- **Repositories address one stream.** They load and save by id. There is no `find`, `query` or
  `list`, on purpose. Anything you want to look up (an order's allocation total, a customer's
  available credit, the charges still to settle) comes from a projection you build from the event
  stream.

## Paid-state comes from allocation, not from payment

This is the rule people most often get wrong, so it comes first.

A payment succeeding does not make an order paid. Funding being **allocated** to the order does.
Allocation is the accounting fact that links a funding source (a captured payment, an application of
customer credit, a lender's advance) to an obligation.

Why the indirection? Because one order can be funded by several sources, and one source can fund
several orders:

> A £1,000 sofa is funded by a £100 card deposit, £50 of store credit and an £850 advance from a
> lender. That is three funding sources against one obligation. Only the Allocation context knows how
> much of the £1,000 is covered at any moment.

It also makes reversals honest. A chargeback reverses the allocation from that card payment; the
order's allocated total drops, and the order falls back to partially paid. The store credit and the
lender's advance are untouched, because they were allocated separately. If the customer then pays what
is left by card, `OrderSettlementProcess` allocates that payment too, and the order becomes paid again.

In practice:

1. When an order is placed with something to pay, you open an `Allocation` for its amount
   due.
2. Funding is allocated to it. In production `OrderSettlementProcess` decides this and emits an
   `AllocateFunding` command; you apply it.
3. Your handler reacts to `billing.allocation.recorded` (and to chargebacks and finance clawbacks), compares
   the allocation total with the order's frozen amount due, and calls `markPaid()`,
   `markPartiallyPaid()` or `markUnpaid()` on the order.

Nothing in the core drives the order's paid state for you. Refunds are the one reversal that does not
go through that handler: a refunded order moves to `partially_refunded` or `refunded`, not back to
partially paid. The [ordering guide](guides/ordering.md#paid-state-driven-by-allocation-applied-by-you)
shows the handler and exactly when to run it, and the [allocation guide](guides/allocation.md) shows
the aggregate.

## Aggregates guard, policies decide

Each aggregate root is thin. Its command methods ask a pure, static policy in `Core` whether the change
is allowed, and then record an event. The policy holds the actual rule:

```php
// inside Order
public function place(Instant $placedAt): void
{
    $pricing = OrderPolicy::priceForPlacement($this->state, $this->origin, $this->lines, $this->discounts);

    $this->recordThat(new OrderPlaced($pricing->totals, $placedAt));

    if ($pricing->netsToCredit()) {
        $this->recordThat(new OrderNettedToCredit($pricing->creditExcess));
    }
}
```

What this means for you:

- **Refusals are deterministic.** The same state and the same command always give the same answer.
  There is no clock read, database call or random id inside a decision.
- **A refused command records nothing.** Every guard runs before the first event is recorded, so
  catching the exception and carrying on cannot leave a half-applied change in the aggregate.
- **You can test a refusal without doubles.** `Testing\Scenario\AggregateScenario` replays prior
  events, runs a command and asserts either the events recorded or the refusal raised. See
  [testing](testing.md).

## Refuse, or cap and report the excess

When a command asks for more than is possible, the aggregate almost always **refuses**. Applying £100
of a customer's £60 balance does not apply £60. It returns a rejection, and nothing moves.

Capping would move a different amount of money than the caller asked for. Any saga or handler built on
the request would then under-distribute the rest, silently.

There is exactly one exception: **allocating money that has already arrived.** If £50 of captured
card funding is offered to an order that owes £42, the allocation records £42 against the order and an
`billing.allocation.overpayment_detected` event for exactly £8. Refusing would not send the £8 back. It would
leave real cash recorded against nothing. So the excess becomes a fact you must deal with (refund it,
or credit it to the customer's balance).

Reversals go back to refusing. Reversing more than a funding source allocated throws, because a
reversal is an instruction, not an arrival.

A top-up's chargeback is the same rule seen from the other side: the scheme has already **taken**
the money. The balance cannot refuse the claim, so it splits it. It gives up what it still holds and
records the rest as owed by the customer, exactly, on one `billing.balance.chargeback_recovered` fact. The
balance never goes negative, and nothing of the claim is dropped.

A balance that settles shortfalls from credit is not an exception either. A new credit is recorded in
full, and then split: what is owed takes its share first, oldest first, and the rest is spendable. No
request is resized and nothing is refused, so every penny is on a fact.

The rule of thumb, if you add operations of your own:

> **Refuse when the caller can still act on the refusal. Cap and report the exact excess only when
> the money has already arrived and refusing would lose track of it.**

## Process managers decide, you act

`Core\Process` holds nine sagas (process managers). Each one coordinates a flow that spans contexts:
settling an order, capturing an authorization in time, collecting a direct debit, handling a
chargeback, and so on. The [process managers guide](guides/process-managers.md) covers each one.

A saga is a pure decision function. It never touches a repository, a gateway or a clock:

- **Facts arrive pre-resolved.** If a saga needs to know what an order still owes, it says so through
  `requires()`, and your runner answers from a projection before calling `handle()`.
- **No clocks, no ids.** Time comes from the message itself (`$input->recordedAt()` reads the
  recording-time header). Identities are derived from the message (`$input->derivedIdentity('capture')`),
  so the same message always derives the same id.
- **The output is a `ProcessReaction`**: an ordered list of effects (commands to dispatch, deadlines to
  schedule or cancel, notifications to publish). Order matters, because cancelling a deadline and then
  scheduling its replacement is not the same as the reverse. The order is per process instance: one
  saga's effects keep their order across all its reactions, and different instances are independent.
- **Every effect has an `EffectKey`**, built from the process identity, the message's event id and the
  effect's position. Handling the same message twice produces byte-identical keys, which is what lets
  your effect applier skip work it has already done.
- **Redelivery changes nothing.** A message the saga has already seen leaves an empty reaction.

You run the loop: route each message to the sagas that care, load their state, resolve facts, call
`handle()`, save state and the reaction together, and then apply the effects in order.
[Integration](integration.md) walks through that runner, and
[`examples/04-a-saga-decides.php`](../examples/04-a-saga-decides.php) calls a saga directly so you can
see the shape.

## Values versus exceptions

The package draws one consistent line.

**Expected outcomes are values.** They can happen in normal operation, so the type makes you handle
them. They use `Result` and `Option` from `gosuperscript/monads`:

| Call | Returns | The "no" case |
|---|---|---|
| any gateway operation, e.g. `SupportsInstantCharge::charge()` | `Result<GatewayAck, GatewayError>` | the provider declined or failed |
| `CustomerBalance::applyToOrder()` | `Result<Money, BalanceRejection>` | not enough credit in that currency |
| `Refund::request()` | `Result<Refund, RefundRejection>` | the refund would break a cap or rule |
| `Ledger::recordTransaction()` / `recordEntry()` | `Result<JournalSource, ClosedAccountingPeriod>` | the entry is dated in a closed period |
| `ProcessStateStore::save()` | `Result<SavedProcess, ConcurrentProcessModification>` | another worker saved first |
| `Order::amountDue()` | `Option<Money>` | the order is not placed yet |
| `PlacementPolicy::postPlacement()` | `Option<JournalEntry>` | the placement moved no money |

```php
$balance->applyToOrder($orderId, Money::of('100.00', 'GBP'))->match(
    err: fn (BalanceRejection $rejection) => $this->tellTheCustomer($rejection->message),
    ok: fn (Money $applied) => $this->carryOn($applied),
);
```

**Mistakes in your code throw.** They mean the wiring is broken or an invariant was ignored, and the
right response is to stop and fix the code:

- `DomainException` from an aggregate command that is not allowed in the current state (adding a line
  to a placed order, marking an order paid with the wrong amount, reversing more than was allocated).
- `UnbalancedJournalEntry` when journal lines do not balance.
- `InvalidArgumentException` from a value object's constructor (a negative discount, an order line whose
  total does not add up).
- `Psl\Exception\InvariantViolationException` from the ledger package, for an empty identifier, an empty
  part of an account code, or an entry that does not match its transaction. It is a `RuntimeException`, but
  never one to retry.
- `LogicException` when a required message header is missing (`EventId::of()`,
  `ProcessInput::recordedAt()`) or two tenants are claimed for one message (`TenantMessageDecorator`).
- `UnsupportedTransactionType` and a `GatewayRegistry` miss when you ask
  for something you composed wrongly.

A good test of which side a case belongs on: could a correctly built application hit it on a normal
day? A card decline, yes. A journal entry that does not balance, no.

## A gateway acknowledgement is not money

Gateway calls return `Result<GatewayAck, GatewayError>`. An `Ok(GatewayAck)` means the provider
**accepted the instruction and gave you a reference**. It does not mean money moved.

The outcome arrives later, usually by webhook. You write one `GatewayEventTranslator` per provider. It
takes a `RawGatewayEvent` and returns zero or more core commands, such as capturing or failing a
payment. That translator is the only place a provider's payload shape appears. Nothing past it knows
which provider you use.

The core also never branches on a provider's name. `PaymentGateway` has a single method,
`provider()`. Everything else is a narrow capability interface, and an adapter implements only what its
provider really does:

| Capability | Operations |
|---|---|
| `SupportsInstantCharge` | `charge()` |
| `SupportsAuthorizeCapture` | `authorize()`, `capture()`, `void()` |
| `SupportsIncrementalAuthorization` | `incrementAuthorization()` |
| `SupportsAuthorizationReversal` | `reverseAuthorization()` |
| `SupportsMandates` | `collect()` |
| `SupportsRecurring` | `chargeStoredCredential()` |
| `SupportsRefunds` | `refund()` |
| `SupportsCustomerBalance` | `credit()`, `debit()`, `fetch()` |

There is no lender port. A lender's webhooks are translated into lender-advance commands like any
other provider's (see [Lender finance](guides/financing.md)).

`GatewayRegistry::forCapability()` resolves an adapter by capability and provider. If a flow needs to
know what a provider can do, that is a capability, never a `match` on the provider's name.

## Tenancy and other message headers

The core reads a few cross-cutting values from **message headers**, never from event payloads.
`Contracts\Shared\MessageHeaders` names them:

| Header | Meaning | Who sets it |
|---|---|---|
| `tenant_id` | The tenant that owns the message. | `TenantMessageDecorator` |
| `correlation_id` | The workflow a message belongs to. Sagas correlate on it. | your application |
| `causation_id` | The command that caused this event. | `CausationMessageDecorator` |
| `provider` | The external provider a message concerns. | your application |
| `actor` | Who initiated the action. | your application |

For the event id (`Header::EVENT_ID`), the aggregate id and version, and the time of recording
(`Header::TIME_OF_RECORDING`), the package uses EventSauce's own header names rather than inventing
its own. Sagas depend on the event id and recording time being present, so do not strip them.

**Tenancy is header-only.** A `TenantId` never appears in aggregate state or an event payload.
`TenantMessageDecorator` stamps every message on its way out, as one link in your decorator chain:

```php
new TenantMessageDecorator(TenantId::single()),   // or the current tenant, in a multi-tenant app
```

If a message already carries a *different* tenant it throws, because two sources of tenancy truth is a
bug. A single-tenant application still takes part, using the fixed `TenantId::single()`.

The full chain stamps five headers, and sagas refuse a message that is missing any of them: the
event id, the recording time, the event type, `tenant_id` and `correlation_id` (plus `causation_id`
while a saga's command is applied). EventSauce stamps neither the event id nor the correlation id.
[Integration § The decorator chain](integration.md#the-decorator-chain) is the one complete version;
copy that rather than assembling your own.

## Causation

Some sagas need to be sure a fact was caused by *their* command and not by something else that
happened to arrive. A refund saga, for example, should only treat an allocation reversal as its own if
it was the one that asked for it.

The saga cannot stamp that link itself, because it never dispatches anything. So it mints a causation
identity and attaches it to the command (`AddressedCommand::causedBy()`, or
`ProcessReaction::withCausedCommand()`). Your effect applier then runs the command inside that
causation:

```php
// $addressed is an AddressedCommand taken from the saga's reaction
$dispatch = fn () => $this->dispatch($addressed->target, $addressed->command);

$addressed->causation->mapOrElse(
    $dispatch,                                                         // no causation: dispatch as-is
    fn (string $causedBy) => $causationContext->within($causedBy, $dispatch),
);
```

While the callback runs, `CausationMessageDecorator` stamps the `causation_id` header onto every event
the aggregate records. The saga sees the header come back on the resulting fact and knows it is
answering its own request. [Integration](integration.md) shows the full effect applier.

## Permanent identifiers

Some strings are written into your event store and read back for as long as the data exists. From
`v0.1.0` they are frozen. Renaming a PHP class never changes them, and changing one would orphan or
corrupt stored data.

- **Serialized event names**, such as `billing.order.placed` or `billing.allocation.overpayment_detected`. Each context
  declares its names in a `{Context}EventNames::MAP`, and `EventNames::merge()` combines the nine
  maps, failing fast on a malformed name, a class mapped twice, or two classes claiming one name.
- **Stored class names**, such as `billing.order_id` for an aggregate-root id type or `billing.order`
  for an aggregate root, which EventSauce writes into every message's headers.
  `BillingClassNames::inflector()` builds the one inflector that names events, id types and aggregate
  roots together, for your repositories, decorators and serializer; see
  [Integration § The class-name inflector](integration.md#the-class-name-inflector).
- **Transaction-type wire names**, such as `charge` or `refund_to_balance`, stored on
  `billing.ledger.transaction_recorded`.
- **`ProcessType` values**, such as `order_settlement`, which your saga state store partitions on.
- **The `PayloadValues` encodings.** `Money` is always `['amount' => '42.00', 'currency' => 'GBP']` and
  `Instant` is always `['second' => 1750000000, 'nano' => 0]`.
- **Enum values stored in payloads**, such as `OrderOrigin::Checkout` (`checkout`) or
  `CreditSource::Goodwill` (`goodwill`).
- **Persisted saga state shapes.**

If a meaning ever has to change, the package adds a new event or name alongside the old one. It never
renames. The full lists are in [reference/event-names.md](reference/event-names.md),
[reference/class-names.md](reference/class-names.md),
[reference/transaction-types.md](reference/transaction-types.md) and
[reference/sagas.md](reference/sagas.md), and [stability](stability.md) spells out the promise.

## What you import from where

The code is split into four namespaces under `JoelButcher\Billing`. None of them depends on a framework,
a database or an HTTP client; the only libraries underneath are Brick, EventSauce, PSL, PSR and the
monads package.

| Namespace | What is in it | You use it for |
|---|---|---|
| `Contracts` | Ports, value objects, identifiers, enums, aggregate-root and repository interfaces, the saga contract. | Type-hinting. Your adapters implement these ports; your handlers depend on these interfaces. |
| `Core` | Command DTOs, events, pure policies, the nine sagas, event-name maps, ledger factories and policies. | Building commands, reading events in projections, posting to the ledger, running sagas. |
| `Infra` | The aggregate roots, one namespace per context (`Infra\Ordering\Order`), and the message decorators in `Infra\Shared`. | Creating aggregates and wiring EventSauce repositories. |
| `Testing` | In-memory ports, recording gateway fakes, `AggregateScenario`. | Your test suite. They are shipped as normal code, so you do not need a dev-only package. |

Aggregate-root interfaces in `Contracts` take value objects, not the `Core` command DTOs: the order
interface has `addLine(OrderLine $line)`, not `addLine(AddOrderLine $command)`. The DTOs are the
message layer (what arrives over your bus, what a saga emits), and a handler turns one into the
matching aggregate call.

## The ledger balances or refuses

`JournalEntry::of()` adds up debits and credits per currency and throws `UnbalancedJournalEntry` on any
difference, or if there are no lines at all. There is no tolerance and no rounding allowance.
`JournalLine` amounts are always positive: the side (debit or credit) carries the direction, not the
sign.

Entries are never edited. A wrong entry is corrected with a reversing entry
(`Ledger::reverse()`), and once a period is closed the ledger refuses anything dated inside
it. These rules belong to [`joelbutcher/ledger`](https://github.com/joelbutcher/ledger-php), the package
billing's journal is built on. The [ledger guide](guides/ledger.md) covers what billing adds: charts of
accounts, posting policies, tax and agency.
