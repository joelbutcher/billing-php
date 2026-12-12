# Process managers

Aggregates guard their own rules, but a real checkout spans several of them: an order is placed, a
payment is captured, the money is allocated, the order is marked paid. **Process managers** (sagas) are
what sequence that. The package ships nine of them.

Every saga here follows the same contract:

- **It decides; it never acts.** `handle()` folds one message into the saga's state and leaves a
  `ProcessReaction`: an ordered list of commands to apply, deadlines to schedule or cancel, and
  notifications to raise. The saga holds no repository and touches no aggregate.
- **It is a pure function of the message, its state and the facts it was given.** It reads no clock and
  generates no ids. Identities are derived from the event being handled, so handling the same event twice
  produces byte-identical effect keys.
- **It tolerates redelivery.** A message that changes nothing leaves an empty reaction.
- **It stays live until what it set in motion is acknowledged.** A saga that commanded an allocation
  waits for Allocation to confirm it before it reports complete.

**You run them.** The core ships no runner and no production state store or scheduler, because those
depend on your database and queue. `Testing\InMemory` has an in-memory `InMemoryProcessStateStore` and
`InMemoryDeadlineScheduler` for tests. [Integration](../integration.md) describes the loop, and
[`examples/05-process-runner.php`](../../examples/05-process-runner.php) is a small working version.
[`examples/04-a-saga-decides.php`](../../examples/04-a-saga-decides.php) calls a saga directly so you can
see exactly what it returns.

The exhaustive per-saga catalogue (process types, subscriptions, routing, facts, state classes) is in
[Sagas](../reference/sagas.md). This page explains what each one is for and what it needs from you.

## What the sagas need from you

### A correlation id on every message in a workflow

Sagas find their state from the `correlation_id` header, always together with `tenant_id`. Nothing in
the core stamps `correlation_id`: write a message decorator that gives every event in one customer flow
(the order, its payments, its allocation, its refunds, any lender advance) the same value. A payment
recorded under a different correlation id from its order is invisible to that order's saga.

`Core\Process\MessageCorrelation::keyFor()` builds the state key from a message and throws, naming the
header, if one is missing.

### A factory per process type

Five of the nine sagas take a time window as their first constructor argument, and every saga takes its
restored state as its last. Your state store saves what `state()` returns, which every `ProcessManager`
provides, but your runner and your state store need a factory per process type to build a saga again,
not `new $class()`:

```php
use Brick\DateTime\Duration;
use JoelButcher\Billing\Contracts\Process\LenderAdvanceReturnState;
use JoelButcher\Billing\Contracts\Process\LenderAdvanceState;
use JoelButcher\Billing\Contracts\Process\OrderSettlementState;
use JoelButcher\Billing\Contracts\Process\PaymentCollectionState;
use JoelButcher\Billing\Contracts\Process\PaymentCompensationState;
use JoelButcher\Billing\Contracts\Process\RefundCoordinationState;
use JoelButcher\Billing\Contracts\Process\SettlementReconciliationState;
use JoelButcher\Billing\Contracts\Process\PrepaymentChargebackState;
use JoelButcher\Billing\Core\Process;

$sagas = [
    'order_settlement'          => fn (?OrderSettlementState $s) => new Process\OrderSettlementProcess(Duration::ofDays(7), $s),
    'auth_capture'              => fn (?PaymentCollectionState $s) => new Process\AuthCaptureProcess(Duration::ofDays(7), $s),
    'direct_debit_collection'   => fn (?PaymentCollectionState $s) => new Process\DirectDebitCollectionProcess(Duration::ofDays(5), $s),
    'chargeback'                => fn (?PaymentCompensationState $s) => new Process\ChargebackProcess(Duration::ofDays(10), $s),
    'refund_coordination'       => fn (?RefundCoordinationState $s) => new Process\RefundProcess(Duration::ofDays(10), $s),
    'lender_advance'            => fn (?LenderAdvanceState $s) => new Process\LenderAdvanceProcess($s),
    'lender_advance_return'     => fn (?LenderAdvanceReturnState $s) => new Process\LenderAdvanceReturnProcess($s),
    'settlement_reconciliation' => fn (?SettlementReconciliationState $s) => new Process\SettlementReconciliationProcess($s),
    'prepayment_chargeback'         => fn (?PrepaymentChargebackState $s) => new Process\PrepaymentChargebackProcess($s),
];
```

The windows above are examples. Choose values that match your providers and your business. Every
window must be positive.

| Process type | Window | What it measures |
|---|---|---|
| `order_settlement` | `paymentWindow` | How long the customer has to pay, from placement and again from every resume |
| `auth_capture` | `authorizationWindow` | How long the provider holds an authorization |
| `direct_debit_collection` | `confirmationWindow` | How long the scheme normally takes to confirm |
| `chargeback` | `evidenceWindow` | How long the scheme allows for evidence (a reminder only) |
| `refund_coordination` | `gatewayWindow` | How long a refund may go unanswered before someone is told |

Process type strings are permanent: they are the key your state store partitions on.

### Facts

A saga never queries. When it needs to know something about the read side, `requires()` returns a
`FactRequest` and your runner answers it before calling `handle()`. There are three kinds:

| `FactRequest` | Answer with | Used by |
|---|---|---|
| `outstanding(OrderId ...)` | `ObligationTargetResolver::outstanding()`: each order's allocation stream and what it still owes | `OrderSettlementProcess`, `AuthCaptureProcess`, `DirectDebitCollectionProcess`, `LenderAdvanceProcess` |
| `allocatedBy(string $sourceKey, OrderId ...)` | `ObligationTargetResolver::allocatedBy()`: what one funding source has allocated to each order | `RefundProcess`, `ChargebackProcess`, `LenderAdvanceReturnProcess` |
| `availableBalance(OrderId ...)` | `AvailableBalance` values from your own customer-balance projection | `OrderSettlementProcess` |

Wrap the answer with `ProcessFacts::forRequest($request, ...$targets)` or
`ProcessFacts::forBalances($request, ...$balances)`. Answer in the order you were asked: when a lender
advance pays several orders, that order is the priority the advance pays them in.

You implement `ObligationTargetResolver` over your allocation projection. There is no port for available
balance; build `new AvailableBalance($orderId, $customerBalanceId, $available)` from your balance
projection. A saga that is handed facts that do not answer its question treats that as "not known yet"
and waits, rather than guessing.

### An effect applier

Apply a reaction's effects in the order they appear, de-duplicated by their `EffectKey`:

- **Commands** are `AddressedCommand`s: retrieve `$target`, apply `$command`, persist. Some carry a
  **causation** identity. Apply those inside `CausationContext::within($causation, ...)`, with
  `CausationMessageDecorator` in your decorator chain, so every event the command records carries the
  `causation_id` header. `RefundProcess` and `ChargebackProcess` only accept an allocation reversal that
  carries their causation back; without it they wait forever.
- **Deadlines** go to your `DeadlineScheduler`. When one fires, dispatch a `DeadlineFired` message
  through the runner like any other event.
- **Notifications** go to your own handlers (see [below](#notifications)).

[Integration](../integration.md) covers the store, the runner and the applier in detail.

### The handlers the sagas rely on

Some steps are deliberately left to you:

- **Open an allocation for each order.** No saga opens one. When an order is placed with a positive
  amount due, open an allocation stream for it (`Allocation::open()`) and make it findable by
  your `ObligationTargetResolver`.
- **Mark the order paid.** Sagas allocate money; they do not change the order's paid state. On
  `billing.allocation.recorded`, and after the `PaymentChargedBack` notification and a
  `LenderAdvanceReturned` for a clawback, read the allocation total and call `markPaid()`, `markPartiallyPaid()` or
  `markUnpaid()`. Not on every `billing.allocation.reversed`: a refund's reversal must leave the order `paid` so
  that your `RefundSettled` handler can mark it refunded. Keep running the handler on
  `billing.allocation.recorded` after a chargeback or clawback too: that is how an order the customer pays
  again returns to `paid`. See [Ordering](ordering.md#paid-state-driven-by-allocation-applied-by-you).
- **Complete or refund the order.** `OrderSettlementProcess` stays open while the order is paid, so that
  a payment taken after a reversal still reaches the order. It completes on `billing.order.completed`,
  `billing.order.marked_refunded`, `billing.order.marked_partially_refunded`, `billing.order.expired` or `billing.order.cancelled`.
  Call `complete()` on orders you have fulfilled so their settlement process can close. Its deadline is
  never re-armed after payment, so expire an order that falls back and is never paid again. A
  partially paid order cannot be cancelled; cancelling is available only once a full reversal has
  put the order back to `placed`.
- **Mark the order refunded.** On `RefundSettled`, call `markPartiallyRefunded()` or `markRefunded()`
  with the order's cumulative refunded total. See [Ordering](ordering.md#refunded-state).
- **Settle balance refunds.** Credit the customer's balance and call `succeed()` on a refund routed to
  stored balance. See [Refunds](refunds.md).
- **Credit top-ups naming their payment.** When a payment that funds no order is captured, credit the
  customer's balance with `CreditOrigin::prepaymentFor($paymentId, $charge, $capture)`, carrying the payment's
  `correlation_id`. That credit is how `PrepaymentChargebackProcess` knows which balance to recover a
  chargeback from, and the charge is what lets the customer withdraw the top-up later.
- **Route shortfall settlements to their order.** When a balance settles shortfalls from credit, a
  credit can record `billing.balance.applied_to_order` for orders placed under other correlation ids. Add
  `Infra\Shared\ShortfallCorrelationMessageDecorator` to the balance repository's decorator
  chain, after your own correlation decorator, so every shortfall fact carries its order's
  `correlation_id` and reaches that order's settlement saga. See
  [Integration](../integration.md#settling-shortfalls-from-new-credit).
- **Post to the ledger.** Sagas never touch the ledger.

## The nine sagas

### Order settlement (`order_settlement`)

Follows one order from placement until the order can no longer need money: completed, refunded,
partially refunded, expired or cancelled.

- **On `billing.order.placed`** it arms the payment deadline (commanding `SetPaymentDeadline` on the order and
  scheduling the deadline) and asks for the customer's available balance. If there is credit, it draws on
  it first with `ApplyBalanceToOrder`, never for more than the order owes. An order placed at zero is
  settled immediately, with no deadline and no draw.
- **When your `AvailableBalance` answer says the balance settles shortfalls from credit**, the draw is
  a claim: it commands `RecordBalanceShortfall` for everything the order has left to fund, and the
  balance pays what it holds towards it and claims the rest in one write, so no credit can land between
  the two and two orders planned on the same credit both end up correctly claimed. Every payment
  towards the claim, that first one included, is a `billing.balance.applied_to_order` with `settles_shortfall`
  set; the saga allocates each whatever phase the order is in, because the credit has already left the
  balance. As soon as other money reaches the order (a one-shot payment it follows, credit applied by
  hand from that balance, a lender's advance), or the order is paid, expiring or final, it commands
  `ReleaseBalanceShortfall`, and only after it has seen `billing.balance.shortfall_recorded`, so the release
  never overtakes the claim. The balance answers every such release, so the claim always closes. A
  settlement that reaches a process holding no claim for it raises `ShortfallSettlementUnclaimed`. A
  balance that does not settle shortfalls is drawn on with `ApplyBalanceToOrder` as before.
- **It follows one-shot payments**: `instant` and `recurring` payments that name the order. When one is
  captured it commands `AllocateFunding` for the captured amount. Auth/capture and direct-debit payments
  belong to their own sagas, so the money is never allocated twice. A capture that arrives before its
  order is held and allocated once the order exists.
- **On a declined payment**, or when a balance draw covers less than it was offered, it raises
  `FallbackPaymentMethodRequested`.
- **On `billing.order.settlement_suspended`**, which you record with `suspendSettlement()` on the order (for
  example while a lender considers finance), it cancels the payment deadline. **On
  `billing.order.settlement_resumed`** it arms a fresh deadline from that moment and raises nothing: whether the
  customer needs another way to pay is your decision. When `billing.lender_advance.funded` names the order it
  waits for Allocation, and `LenderAdvanceProcess` allocates the advance.
- **When the deadline fires** it commands `ExpireOrder`, and collection ends: a decline raises no
  fallback request and credit you apply by hand is not taken on.
  It still follows payments for the order until `billing.order.expired` arrives, so if the order was paid a
  moment earlier and refuses the expiry, the late `billing.order.marked_paid` moves the saga to paid.
- **After the order is marked paid** it stops collecting: the deadline is cancelled and never re-armed,
  no balance is drawn and no fallback is requested. It still allocates `instant` and `recurring`
  payments that name the order, so a customer who pays again after a chargeback or a clawback settles
  the order without anything reopening. A payment beyond what is owed spills as an overpayment. Of the
  customer's balance it takes on only the answer to its own draw; credit you apply yourself is yours
  to allocate. Both rules hold after the order becomes final too, while the saga waits on payments it
  was already following: a decline then requests no fallback.
- **It counts only its own offers.** A dispute won after a chargeback allocates the original capture
  again under the same funding source. Once the stream has explained the saga's own offer in full,
  such facts are not counted against it and do not keep the saga open.
- **When the order is cancelled or expires** it commands `CloseAllocation`, so money that still arrives
  for the order is recorded as an overpayment rather than paying an order that has ended. If it has not
  offered anything yet, it asks for the order's outstanding amount to learn which stream to close.
- **It completes** when the order is completed, refunded, partially refunded, expired or cancelled (or
  placed at zero), it holds no money still waiting to be allocated, and any claim it recorded on the
  balance has been settled in full, or released and every settlement the release counted seen. An expiry or a cancellation you
  make yourself counts as much as its own. A refund never reopens collection.

### Auth/capture (`auth_capture`)

Follows an `auth_capture` payment that funds an order.

- On `billing.payment.authorized` it arms the authorization window.
- Each `billing.payment.captured` is allocated to the order with `AllocateFunding`. Once the whole authorization
  has been captured, the window is cancelled.
- If the order is cancelled before anything was captured, it commands `VoidAuthorization`.
- If the window fires with nothing captured, it commands `ExpireAuthorization`. A partly captured hold
  lapses at the gateway with nothing for the core to record.
- A decline raises `FallbackPaymentMethodRequested`. So does an authorization expiry you record
  yourself before the window fires. An expiry the saga commanded itself does not: the saga closes when
  its window fires, so it raises nothing for the `billing.payment.authorization_expired` that follows. Decide
  for yourself whether to collect that order some other way.

### Direct debit collection (`direct_debit_collection`)

Follows a `mandate` payment that funds an order.

- On `billing.payment.submitted` it arms the confirmation window.
- On `billing.payment.confirmed` it allocates the amount with `AllocateFunding` and cancels the window.
- On `billing.payment.failed` it raises `FallbackPaymentMethodRequested`.
- If the window fires first, it raises `DirectDebitConfirmationOverdue` and **stays open**, so a late
  confirmation is still allocated. If the order ended meanwhile, its closed allocation records the money
  as an overpayment.
- If a confirmation arrives and your resolver does not answer for the order, it raises
  `CollectionUnallocated` rather than dropping the money, and stays open.

### Chargeback (`chargeback`)

Follows every payment that funds an order, waiting for a dispute.

- On `billing.payment.disputed` it reverses the disputed amount from the payment's allocation (capped at what the
  payment still has allocated), with a caused `ReverseAllocation`. It arms the evidence window, which
  raises `ChargebackEvidenceDue` when it fires.
- Once Allocation confirms the reversal it raises `PaymentChargedBack`. The order falls back to partially
  paid or unpaid when your handler re-reads the totals.
- When the dispute is resolved **won**, it puts the money back with a caused `AllocateFunding`. If the
  order was cancelled or expired in the meantime, its allocation is closed and the restored money is
  recorded as an overpayment instead. Either
  way, once the episode is over it raises `PaymentDisputeClosed`.
- It never completes, because a payment can be disputed again.

### Top-up chargebacks (`prepayment_chargeback`)

Follows every payment that funds no order (a top-up), waiting for a dispute. A top-up has no
allocation, so `ChargebackProcess` never starts for one.

- It learns which balance the top-up funded from the `billing.balance.credited` that names the payment.
- On `billing.payment.disputed` it raises `PaymentChargedBack` at once, naming no order and reversing nothing,
  so `shortfall()` is the whole claim. It then commands `RecoverChargeback` on that balance. A claim
  that arrives before the credit waits for it, and a credit that arrives before the payment's own
  facts is remembered. A claim that arrives while an earlier episode still awaits the balance is
  raised at once and queued until that episode ends. A claim made while an earlier one is still
  unresolved, which the Payment lifecycle never produces, is not taken on: it raises
  `OverlappingTopUpClaimEscalated`, because a resolution names no dispute and could otherwise be
  credited to the wrong claim.
- A resolution that arrives before the saga knows the balance raises
  `TopUpClaimAwaitingBalanceEscalated`. The episode keeps waiting for the credit and never closes on its
  own. A top-up credited to a provider-held balance (`pushGatewayCredit()`) is not recovered by this saga.
- The balance gives up what it still holds and records the rest as owed by the customer, on
  `billing.balance.chargeback_recovered`. It never goes negative.
- When the dispute is resolved **lost**, it raises `PaymentDisputeClosed` once the recovery is
  acknowledged. When it is **won**, it commands `RestoreChargebackRecovery`, which gives the recovery
  back and clears what was owed, and raises `PaymentDisputeClosed` when the balance acknowledges it.
- A redelivered dispute, resolution or balance fact changes nothing. The balance records at most one
  recovery and one restoration per dispute, so a re-applied command cannot debit twice either.
- It never completes, because a payment can be disputed again.

```php
$saga = new PrepaymentChargebackProcess($savedState);
$saga->handle($input);   // billing.payment.disputed on a top-up the saga has seen credited

$saga->reaction()->notifications();   // [PaymentChargedBack(orders: [], disputed: £20, reversed: £0)]
$saga->reaction()->commands();        // [RecoverChargeback(balance, payment, 'evt_dispute_1', £20)]
```

### Refund (`refund_coordination`)

Follows refunds against each payment that funds an order.

- On `billing.refund.requested` it arms the refund window, on either route.
- On `billing.refund.succeeded` it reverses the refunded amount from the payment's allocation, capped at what is
  still allocated, with a caused `ReverseAllocation`. Nothing is reversed before the refund succeeds.
- On `billing.refund.failed` it cancels the window.
- When the reversal is confirmed it raises `RefundSettled`. If the window fires first it raises
  `RefundOutcomeOverdue`.
- On `billing.refund.reversed`, once that refund's reversal has settled, it gives back what the reversal
  took out with a caused `AllocateFunding`, and raises `RefundReversalSettled` when the stream has
  accounted for it.
- It never completes, because a charge can be refunded again while anything is left.

### Lender advance (`lender_advance`)

Shares a lender's advance across the orders it pays for. See [Lender finance](financing.md).

- On `billing.lender_advance.funded` it asks what each order still owes and commands one `AllocateFunding` per
  order with the `lender_advance` source, paying the orders in the order the advance lists them.
  Whatever is left goes to the last order, where Allocation caps it and records any overpayment.
- It completes once every allocation has been acknowledged.

### Lender advance return (`lender_advance_return`)

Takes money going back to a lender out of the orders its advance paid for. One instance per advance,
handling every return on it.

- On `billing.lender_advance.clawback_recorded`, `billing.lender_advance.refunded_to_lender` or `billing.lender_advance.ended_early` it reverses that amount from the advance's allocations, capped at
  what the advance still has allocated, with caused `ReverseAllocation` commands.
- It remembers what each allocation has left after the reversals it has already asked for, so a second
  return handled before the first one's reversals land never asks an allocation for more than it holds.
- When a return's reversals are confirmed it raises `LenderAdvanceReturned` for that return, or
  `LenderAdvanceEndingReturned` for an early ending. It never completes, because another return on the same advance may follow.

A commission clawback moves no allocation, so neither saga follows it.

### Settlement reconciliation (`settlement_reconciliation`)

- Each `billing.settlement.discrepancy_detected` becomes one `SettlementDiscrepancyEscalated`, dated by the
  report it came from.
- It issues no commands, needs no facts, and never completes: its record of what it has already escalated
  is what stops a redelivery alerting twice. See [Settlement](settlement.md).

## Notifications

Notifications are how a saga tells your application something happened that a person or another system
should act on. Subscribe to the ones you care about; each is a plain `final readonly` class under
`Core\Process\Notification`.

| Notification | Raised by | What to do with it |
|---|---|---|
| `FallbackPaymentMethodRequested` | `OrderSettlementProcess`, `AuthCaptureProcess`, `DirectDebitCollectionProcess` | Ask the customer for another way to pay. This is your dunning hook for declines; an authorization the saga expired itself does not raise it |
| `DirectDebitConfirmationOverdue` | `DirectDebitCollectionProcess` | Chase the scheme; the collection may still confirm |
| `ChargebackEvidenceDue` | `ChargebackProcess` | Submit evidence to the provider |
| `PaymentChargedBack` | `ChargebackProcess`, `PrepaymentChargebackProcess` | The reversal is done, or a top-up was taken back; update your records |
| `PaymentDisputeClosed` | `ChargebackProcess`, `PrepaymentChargebackProcess` | The dispute episode is over (won or lost) |
| `RefundSettled` | `RefundProcess` | Update the order's refunded state |
| `RefundOutcomeOverdue` | `RefundProcess` | Investigate a refund nobody answered |
| `RefundReversalSettled` | `RefundProcess` | Take the refund out of your refunded total, recompute paid state, and decide how to pay the customer |
| `LenderAdvanceReturned` | `LenderAdvanceReturnProcess` | Money went back to the lender and the named orders are paid for by that much less. For a clawback (`kind` is `AdvanceReturnKind::Clawback`), recompute their paid state and decide whether to collect another way; for a refund to the lender, add it to their refunded totals |
| `LenderAdvanceEndingReturned` | `LenderAdvanceReturnProcess` | The lender ended the agreement early and the named orders are paid for by its whole figure less. Add its `undone` part to their refunded totals and treat its `owedAgain` part as after a clawback |
| `OverlappingTopUpClaimEscalated` | `PrepaymentChargebackProcess` | Investigate a claim made while an earlier one on the same top-up was unresolved; nothing was recovered for it |
| `TopUpClaimAwaitingBalanceEscalated` | `PrepaymentChargebackProcess` | Find the top-up's balance and credit it with `prepaymentFor()`; the episode waits until then |
| `SettlementDiscrepancyEscalated` | `SettlementReconciliationProcess` | Open a ticket for finance |

## What the sagas do not do

- They do not open allocation streams or change an order's paid state (see above).
- They allocate whole amounts against an order's obligation. Line-level allocation
  (`allocateAcrossLines()`) is yours to call if you need it. See [Allocation](allocation.md).
- They do not talk to gateways or lenders. Anything that needs a provider call is your handler's job.
- They do not credit customer balances, including for refunds, overpayments and top-ups. The one
  balance movement a saga commands is a top-up's chargeback recovery and its restoration.
- They do not resolve settlement discrepancies, ever.

## Writing your own

The `ProcessManager` interface is public. You can register your own sagas beside the shipped ones, for
example to activate a service once an order is paid. See [Extending](../extending.md), and
[Testing](../testing.md) for how to test one.

Worked scenarios for the shipped sagas are in
[`features/process.feature`](../../features/process.feature) (plain-English scenarios, written in Gherkin and run by the test suite with Behat).
