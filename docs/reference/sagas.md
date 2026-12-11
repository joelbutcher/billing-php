# Sagas

The core ships nine process managers (sagas) under `JoelButcher\Billing\Core\Process`. Each one
coordinates a flow that spans several aggregates: collecting an order, following an authorization,
compensating a chargeback, distributing a lender's advance, and so on.

A saga decides and never acts. You hand it a message, its saved state and any facts it asked for;
it updates its state and returns a `ProcessReaction` holding an ordered list of effects (commands to
send to aggregates, deadlines to schedule or cancel, notifications for your application). Your
runner applies those effects. The [Process managers guide](../guides/process-managers.md) explains
how to use them, and [Integration](../integration.md) shows how to run them.

This page is the catalogue. The table below is checked by a test against the shipped classes, so it
cannot drift from the code.

## At a glance

| Process type | Class | Constructor configuration | Starts on |
|---|---|---|---|
| `auth_capture` | `AuthCaptureProcess` | `Duration $authorizationWindow`, then optional `?PaymentCollectionState` | `billing.payment.initiated` for an `auth_capture` payment that funds an order |
| `chargeback` | `ChargebackProcess` | `Duration $evidenceWindow`, then optional `?PaymentCompensationState` | `billing.payment.initiated` for any payment that funds an order |
| `direct_debit_collection` | `DirectDebitCollectionProcess` | `Duration $confirmationWindow`, then optional `?PaymentCollectionState` | `billing.payment.initiated` for a `mandate` payment that funds an order |
| `lender_advance` | `LenderAdvanceProcess` | Optional `?LenderAdvanceState` only | `billing.lender_advance.funded` |
| `lender_advance_return` | `LenderAdvanceReturnProcess` | Optional `?LenderAdvanceReturnState` only | `billing.lender_advance.clawback_recorded`, `.refunded_to_lender` or `.ended_early` |
| `order_settlement` | `OrderSettlementProcess` | `Duration $paymentWindow`, then optional `?OrderSettlementState` | `billing.order.placed` |
| `refund_coordination` | `RefundProcess` | `Duration $gatewayWindow`, then optional `?RefundCoordinationState` | `billing.payment.initiated` for a payment that funds an order, or `billing.refund.requested` |
| `settlement_reconciliation` | `SettlementReconciliationProcess` | Optional `?SettlementReconciliationState` only | `billing.settlement.report_ingested` |
| `prepayment_chargeback` | `PrepaymentChargebackProcess` | Optional `?PrepaymentChargebackState` only | `billing.payment.initiated` for a payment that funds no order (a top-up) |

**Process types are frozen from `v0.1.0`.** The process type is the key your `ProcessStateStore`
partitions saved state by. Renaming a saga class will never change it; changing it would orphan every
saved instance. Each state class's fields keep their meaning in the same way, because you persist them,
though a beta before `v1.0.0` may add a required field with an upgrade note. See
[Stability](../stability.md).

**Keep completed sagas.** Your store must keep a completed saga's state, or at least a marker that its
key completed, and your runner must hand it no further message. A saga starts from the first message
that reaches a fresh instance, so a forgotten one starts again on a redelivery: `order_settlement`
would arm a second deadline and draw on the balance again, `lender_advance` would share the advance out
twice. Completion protects against that only while it is remembered.

## Constructing sagas

Five sagas need a time window, which comes from your provider or your business rules, so the core
cannot pick it for you. All five take the window first and their saved state second. The other four
take only their state. Pass `null` (or nothing) for the state on a fresh instance.

Because of the windows, your runner cannot build a saga with `new $class()`. Give it one factory
per process type instead. The durations here are placeholders; use your own:

```php
use Brick\DateTime\Duration;
use JoelButcher\Billing\Core\Process\AuthCaptureProcess;
use JoelButcher\Billing\Core\Process\ChargebackProcess;
use JoelButcher\Billing\Core\Process\DirectDebitCollectionProcess;
use JoelButcher\Billing\Core\Process\LenderAdvanceProcess;
use JoelButcher\Billing\Core\Process\LenderAdvanceReturnProcess;
use JoelButcher\Billing\Core\Process\OrderSettlementProcess;
use JoelButcher\Billing\Core\Process\RefundProcess;
use JoelButcher\Billing\Core\Process\SettlementReconciliationProcess;
use JoelButcher\Billing\Core\Process\PrepaymentChargebackProcess;

// process type => fn (saved state or null) => saga
$sagas = [
    'order_settlement' => static fn($state) => new OrderSettlementProcess(Duration::ofDays(7), $state),
    'auth_capture' => static fn($state) => new AuthCaptureProcess(Duration::ofDays(7), $state),
    'direct_debit_collection' => static fn($state) => new DirectDebitCollectionProcess(Duration::ofDays(5), $state),
    'chargeback' => static fn($state) => new ChargebackProcess(Duration::ofDays(10), $state),
    'refund_coordination' => static fn($state) => new RefundProcess(Duration::ofDays(3), $state),
    'lender_advance' => static fn($state) => new LenderAdvanceProcess($state),
    'lender_advance_return' => static fn($state) => new LenderAdvanceReturnProcess($state),
    'settlement_reconciliation' => static fn($state) => new SettlementReconciliationProcess($state),
    'prepayment_chargeback' => static fn($state) => new PrepaymentChargebackProcess($state),
];
```

Four of the windowed constructors throw `DomainException` for a window that is zero or negative.
`OrderSettlementProcess` accepts one, then throws the same exception the first time it arms a
payment deadline, inside your message handler. Validate the window when you build your factories so
a bad value fails at startup. Every `ProcessManager` returns what it remembers from `state()`, so your
store can save it after each message.

## How to read the per-saga sections

- **Listens to** is the saga's `correlateBy()`: the events it subscribes to. Every saga reads its
  workflow identity from the `correlation_id` header, and every saga also needs `tenant_id`.
  `DeadlineFired` is the message your scheduler delivers when a deadline comes due.
- **Routing** is what `route()` returns for a message:
  - *workflow itself*: the workflow has one instance and the message is for it;
  - *scoped*: the message names the instance it is for (an order id, a payment id);
  - *every scope in workflow*: the message cannot say which instance it is for, so every instance in
    the workflow sees it and checks for itself.
- **Facts** is what `requires()` asks you to resolve before calling `handle()`. A `FactRequest` has
  one of three kinds: `outstanding` (how much of each order is still unfunded, for money coming in),
  `allocated_by_source` (how much one funding source allocated, for money going back out) and
  `available_balance` (the customer's spendable balance). Outstanding and per-source facts are
  answered with `ObligationTarget` values from your `ObligationTargetResolver`; available balance is
  answered with `AvailableBalance` values from your own projection.
- **Commands** are sent to the aggregate named in brackets. A *caused* command carries a causation
  identity the saga minted, so the resulting event can be told apart from a look-alike.

---

## `order_settlement`: OrderSettlementProcess

Collects a placed order: draws on the customer's balance first, sets and enforces the payment
deadline, allocates captured money, and stands the deadline down while you suspend settlement. After the order is
paid it stops collecting but keeps allocating one-shot payments that name the order, until the order
is completed, refunded, expired or cancelled. One instance per order.

- **State:** `OrderSettlementState`.
- **Configuration:** `Duration $paymentWindow`, how long the customer has to pay. It is applied at
  placement, and again from scratch whenever you resume settlement.
- **Listens to:** `billing.order.placed`, `billing.order.marked_paid`, `billing.order.completed`, `billing.order.marked_refunded`,
  `billing.order.marked_partially_refunded`, `billing.order.expired`, `billing.order.cancelled`, `billing.balance.applied_to_order`,
  `billing.balance.shortfall_recorded`, `billing.balance.shortfall_released`, `billing.balance.shortfall_written_off`, `billing.payment.initiated`, `billing.payment.captured`, `billing.payment.failed`, `billing.allocation.recorded`,
  `billing.allocation.overpayment_detected`, `billing.order.settlement_suspended`, `billing.order.settlement_resumed`,
  `billing.lender_advance.funded`, `DeadlineFired`.
- **Routing:** scoped by order id. Order events use the stream's id, `billing.balance.applied_to_order`, the
  three `billing.balance.shortfall_*` claim facts and `billing.payment.initiated` name their order, and `billing.lender_advance.funded` fans out to every order it
  names. Captures, failures, allocation facts and deadlines go to every scope in the workflow.
- **Facts:** `available_balance` for the order at placement (and until the balance draw has been
  answered); `outstanding` for the order whenever it is holding money to place, when a message
  brings this order's own money, or on `billing.order.cancelled` or `billing.order.expired` when it has not
  yet offered anything and so does not know the order's allocation stream.
- **Commands:** `SetPaymentDeadline`, `ExpireOrder` (order); `ApplyBalanceToOrder`, `RecordBalanceShortfall` and `ReleaseBalanceShortfall` (customer
  balance); `AllocateFunding` (allocation) for captured payments and applied balance;
  `CloseAllocation` (allocation) when the order is cancelled or expires, so money that still arrives is
  recorded as an overpayment. A completed or refunded order's allocation stays open. When the
  `available_balance` answer says the balance settles shortfalls from credit, `RecordBalanceShortfall`
  for the whole remainder IS the draw: the balance pays what it holds and claims the rest in one write,
  and no `ApplyBalanceToOrder` is sent. The claim is released, with a reason, once other money reaches
  the order while it is collected (`superseded`: a one-shot payment it follows, credit applied by hand
  from any balance, a lender's advance), or the order is paid (`paid_elsewhere`), unless it is already
  settled or closed. It is never released once the order is expiring or final: the receivable it settles
  is still owed. `billing.balance.shortfall_written_off` closes it as a release does. A closed claim stays open
  until the saga has seen settlements worth what the release or write-off says `settled` it.
- **Deadlines:** schedules the payment deadline at placement and when you resume settlement, measured
  from the moment the order recorded the resume and replacing any deadline still held, including from
  `expiring` when the order refused the expiry because it was suspended; cancels it when the order is marked paid (or
  completed, refunded or cancelled first) or when you suspend settlement, before or after a lender's
  advance lands. Suspension and resume facts are applied newest first by the order's stream version,
  so a repeated one, or one a later fact has overtaken, changes nothing. It is never re-armed
  once the order has been paid, even if a reversal later leaves money owing. When it fires, the saga
  commands `ExpireOrder`, moves to `expiring` and closes when `billing.order.expired` arrives. **An order whose
  remainder is claimed on the balance stays open while the claim does:** if the claim is still open when
  the deadline fires, the saga drops the deadline, commands nothing and keeps collecting, so credit that
  settles the claim is allocated and the order can be paid. Once the claim is written off or released,
  the saga commands `ExpireOrder` (unless the order is suspended, when a resume arms a fresh deadline). While
  expiring it asks for nothing: no fallback request and no balance draw, and credit you apply by
  hand is not taken on. It still follows payments for the order, so if the order refuses the expiry
  because it was paid just before the deadline fired, the late `billing.order.marked_paid` moves it to paid
  as usual. The order also refuses to expire while its settlement is suspended, so a suspension
  that reaches the saga after the deadline fired puts it back to collecting, held until you resume.
- **Notifications:** `FallbackPaymentMethodRequested` when an instant or recurring payment for the
  order fails, or when the balance covered less than was drawn. Resuming settlement raises none:
  whether the customer needs another way to pay is yours to say. Not raised once the deadline has fired, or the order has been paid or has become final:
  a payment still pending then that later fails is no longer waited on, and nothing asks the
  customer to pay again. `ShortfallSettlementUnclaimed` when a settling `billing.balance.applied_to_order`
  reaches a process holding no claim for it, which almost always means a missing correlation.
- **Completes:** once the order can never need money again (completed, refunded, partially refunded,
  expired, cancelled, or placed with nothing to pay) and the saga holds no money it still has to
  place, and any claim it asked the balance to record has been recorded and then settled in full, or
  released or written off and every settlement that counted seen. An expiry or a cancellation you make
  yourself closes it just as the saga's own expiry does, except that a claim still outstanding is not
  released: the saga stays open, offering any settlement that still arrives to the order's closed
  allocation, which records it as an overpayment, until you write the claim off.
  An order placed with an amount due of zero is settled at once, with no deadline.

It only follows `instant` and `recurring` payments; `auth_capture` and `mandate` payments belong to
the next two sagas, so the same capture is never allocated twice. It does **not** mark the order paid.
Your handler does that from the allocation total.

`billing.order.marked_paid` ends collection, not the process. From then on the saga draws no balance, arms no
deadline and requests no fallback, but it still follows `instant` and `recurring` payments that name
the order and offers their captures to the order's Allocation stream. If a chargeback or money going
back to a lender has taken funding back, that payment fills the gap and your handler marks the order paid
again. If nothing was reversed, Allocation reports the payment as `billing.allocation.overpayment_detected`.
The saga needs no message about the fall-back itself, so it does not matter whether the customer's
payment or your `billing.order.marked_partially_paid` is handled first.

Once the order is paid, and after it becomes final, the only balance application the saga takes on
is the answer to its own draw: an application for exactly the amount it asked for, on the balance it
asked. Credit you apply to the order yourself after a reversal is yours to allocate with
`AllocateFunding`.

The saga counts allocation facts only against offers it made itself. Once the stream has explained
one of its offers in full, later facts naming the same funding source are not its own: a dispute won
after a chargeback restores the original capture under its payment, and credit you allocate by hand
names the balance it came from. Those facts neither count towards the saga's offers nor hold it
open.

Its deadline is never re-armed after payment, so an order that falls back and is never paid again
does not expire by itself. A partially paid order can only be expired, not cancelled; cancelling is
available only once a full reversal has put the order back to `placed`. The saga closes on
`billing.order.expired` or `billing.order.cancelled` and stops following payments for the order.

## `auth_capture`: AuthCaptureProcess

Follows one authorize-then-capture payment: arms the authorization window, allocates captures, voids
the hold if the order is cancelled, and asks for another way to pay when the authorization dies.
One instance per payment.

- **State:** `PaymentCollectionState`.
- **Configuration:** `Duration $authorizationWindow`, how long your provider lets an authorization
  stand.
- **Listens to:** `billing.payment.initiated`, `billing.payment.authorized`, `billing.payment.captured`, `billing.payment.voided`,
  `billing.payment.authorization_expired`, `billing.payment.failed`, `billing.order.cancelled`, `billing.allocation.recorded`,
  `billing.allocation.overpayment_detected`, `DeadlineFired`.
- **Routing:** scoped by payment id for payment events; every scope in workflow for order
  cancellation, allocation facts and deadlines.
- **Facts:** `outstanding` for the order, on `billing.payment.captured`.
- **Commands:** `AllocateFunding` (allocation) per capture; `VoidAuthorization` (payment) when the
  order is cancelled before anything was captured; `ExpireAuthorization` (payment) when the window
  fires with nothing captured.
- **Deadlines:** schedules the authorization window on `billing.payment.authorized`; cancels it once the
  whole authorization is captured or the payment ends.
- **Notifications:** `FallbackPaymentMethodRequested` when the payment fails, or when an
  authorization expiry is recorded from outside the saga before its own window fires. When the
  saga's own window fires it commands `ExpireAuthorization` and closes, so the
  `billing.payment.authorization_expired` that follows raises nothing; deciding how else to collect the order
  is yours. A void does not raise it either, because a void is a decision the business made.
- **Completes:** once no more money can arrive and every capture it allocated has been acknowledged
  by the allocation stream.

## `direct_debit_collection`: DirectDebitCollectionProcess

Follows one direct debit collection from submission to confirmation. One instance per payment.

- **State:** `PaymentCollectionState`.
- **Configuration:** `Duration $confirmationWindow`, how long the scheme normally takes to confirm.
- **Listens to:** `billing.payment.initiated`, `billing.payment.submitted`, `billing.payment.confirmed`, `billing.payment.failed`,
  `billing.allocation.recorded`, `billing.allocation.overpayment_detected`, `DeadlineFired`.
- **Routing:** scoped by payment id for payment events; every scope in workflow for allocation facts
  and deadlines.
- **Facts:** `outstanding` for the order, on `billing.payment.confirmed`.
- **Commands:** `AllocateFunding` (allocation) on confirmation.
- **Deadlines:** schedules the confirmation window on `billing.payment.submitted`; cancels it on
  confirmation or failure.
- **Notifications:** `FallbackPaymentMethodRequested` when the collection fails before
  confirmation; `DirectDebitConfirmationOverdue` when the window passes with no answer. Overdue is an
  alert, not a failure: the saga keeps waiting, because late confirmations are normal.
  `CollectionUnallocated` when a confirmation arrives and the `outstanding` question goes unanswered:
  the money is raised rather than dropped, and the saga stays open for a redelivery it can place.
- **Completes:** once the collection is confirmed or failed and its allocation has been
  acknowledged.

A failure *after* confirmation is not this saga's concern. It arrives as `billing.payment.disputed` and is
handled by `chargeback`.

## `chargeback`: ChargebackProcess

Reverses what a payment allocated when the scheme takes money back, and puts it back if the dispute
is won. One instance per payment, covering every dispute episode on that payment.

- **State:** `PaymentCompensationState`.
- **Configuration:** `Duration $evidenceWindow`, how long the scheme allows for evidence. It only
  drives a reminder: the core takes no part in representment.
- **Listens to:** `billing.payment.initiated`, `billing.payment.disputed`, `billing.payment.dispute_resolved`,
  `billing.allocation.reversed`, `billing.allocation.recorded`, `billing.allocation.overpayment_detected`, `DeadlineFired`.
- **Routing:** scoped by payment id for payment events; every scope in workflow for allocation facts
  and deadlines.
- **Facts:** `allocated_by_source` for this payment against its order, on `billing.payment.disputed`. The
  per-source bound stops one card's chargeback from reversing money another method paid.
- **Commands:** caused `ReverseAllocation` (allocation) for the disputed amount, capped at what this
  payment allocated; caused `AllocateFunding` (allocation) to restore the acknowledged amount when the
  dispute is won.
- **Deadlines:** schedules the evidence window on `billing.payment.disputed`; cancels it on resolution.
- **Notifications:** `PaymentChargedBack` once the reversal is acknowledged (or immediately, when
  the payment had nothing allocated); `ChargebackEvidenceDue` when the evidence window fires;
  `PaymentDisputeClosed` when an episode ends, carrying the won or lost outcome.
- **Completes:** never. A won dispute can be followed by another one, and the saga's record of
  handled messages is what stops a late redelivery from opening a phantom episode.

## `refund_coordination`: RefundProcess

Reverses what the original charge allocated once a refund has actually been paid out. One instance
per payment, covering every refund of that charge.

- **State:** `RefundCoordinationState`.
- **Configuration:** `Duration $gatewayWindow`, how long a refund may sit unresolved before someone
  is told.
- **Listens to:** `billing.payment.initiated`, `billing.refund.requested`, `billing.refund.succeeded`, `billing.refund.failed`,
  `billing.refund.reversed`, `billing.allocation.reversed`, `billing.allocation.recorded`,
  `billing.allocation.overpayment_detected`, `DeadlineFired`.
- **Routing:** `billing.refund.requested` is scoped to the payment its charge names; `billing.payment.initiated` to
  its own payment; the other refund events, allocation facts and deadlines go to every scope in the
  workflow.
- **Facts:** `allocated_by_source` for the charge's payment against its order, on
  `billing.refund.succeeded` (and on `billing.payment.initiated` when a payout arrived before the saga knew its
  payment).
- **Commands:** caused `ReverseAllocation` (allocation) for the refunded amount, capped at what the
  charge still has allocated; caused `AllocateFunding` (allocation) for what that reversal took out,
  once a refund the provider reversed has settled.
- **Deadlines:** schedules a window per refund on `billing.refund.requested`; cancels it when the refund
  succeeds or fails.
- **Notifications:** `RefundSettled` once the reversal is acknowledged; `RefundOutcomeOverdue` when
  a refund's window fires; `RefundReversalSettled` once the allocation of a refund the provider
  reversed has been given back (at once, when its reversal took nothing out).
- **Completes:** never. A charge can be refunded again for as long as any of it remains, and the
  record of refunds already seen is what makes redelivery safe.

Nothing is reversed until the refund has succeeded. For a refund to the customer balance, the core
does not credit the balance or call `succeed()` for you: your handler does both, and the window
alerts you if it never happens.

## `lender_advance`: LenderAdvanceProcess

Shares a lender's advance across the orders it pays for. One instance per advance.

- **State:** `LenderAdvanceState`.
- **Configuration:** none.
- **Listens to:** `billing.lender_advance.funded`, `billing.allocation.recorded`, `billing.allocation.overpayment_detected`.
- **Routing:** `billing.lender_advance.funded` is scoped by the advance's id; allocation facts go to every
  scope in the workflow.
- **Facts:** `outstanding` for every order the advance names, on `billing.lender_advance.funded`.
- **Commands:** one `AllocateFunding` (allocation) per order. Orders are filled up to their
  outstanding amount in the order the advance lists them, and whatever is left goes to the last order,
  where the allocation caps it and records the excess as an overpayment.
- **Deadlines:** none.
- **Notifications:** none.
- **Completes:** once every allocation it commanded has been fully accounted for, as applied money,
  overpayment or a mix.

Everything it needs is on `billing.lender_advance.funded`, so it remembers nothing from before the advance.
Facts that do not answer its question move nothing, and the funding is planned again when it is
delivered again.

## `lender_advance_return`: LenderAdvanceReturnProcess

Takes money going back to a lender out of the orders its advance paid for: a clawback, a refund to
the lender or an early ending. One instance per advance, covering every return on it.

- **State:** `LenderAdvanceReturnState`.
- **Configuration:** none.
- **Listens to:** `billing.lender_advance.clawback_recorded`, `billing.lender_advance.refunded_to_lender`,
  `billing.lender_advance.ended_early`, `billing.allocation.reversed`.
- **Routing:** a return is scoped by its advance's id; reversals go to every scope in the workflow.
- **Facts:** `allocated_by_source` for the advance against each order the return names. The
  per-source bound stops a return from reversing the customer's own deposit.
- **Commands:** caused `ReverseAllocation` (allocation), in the advance's order priority, for the
  amount returned, capped at what the advance still has allocated. Each stream is bounded by your
  `allocated_by_source` answer or by what the saga knows is left there after the reversals it has
  already commanded, whichever is lower, so a second return planned before the first one's
  reversals reach your read side never asks a stream for more than it holds. Two returns on one
  advance can reverse the same amount on the same stream, so only a reversal carrying the
  command's causation acknowledges it.
- **Deadlines:** none.
- **Notifications:** `LenderAdvanceReturned` once every reversal is acknowledged, naming the orders
  that are no longer paid for and the return's `kind` (a clawback or a refund to the lender), which
  the state keeps in `LenderAdvanceState::$kind` while the reversals are in flight. When nothing was left allocated it is raised at once with no orders,
  and its `shortfall()` carries the whole return. An early ending raises `LenderAdvanceEndingReturned`
  instead, with the lender's whole figure as `returned`, its `undone` and `owedAgain` parts, what was
  `reversed` and the `reason`; the state keeps the split in `LenderAdvanceState::$undone` and
  `$reason` while the reversals are in flight. The whole figure is reversed, as for any return: the
  split says what it means for the orders, not how much comes off them.
- **Completes:** never. The lender can take more back for as long as any of the advance is left,
  and the record of returns already planned is what makes redelivery safe.

## `settlement_reconciliation`: SettlementReconciliationProcess

Makes sure every settlement discrepancy reaches a person. It escalates and does nothing else: no
command it emits can resolve, net off or dismiss a discrepancy. One instance per settlement report.

- **State:** `SettlementReconciliationState`.
- **Configuration:** none.
- **Listens to:** `billing.settlement.report_ingested`, `billing.settlement.discrepancy_detected`.
- **Routing:** scoped by settlement id.
- **Facts:** none.
- **Commands:** none.
- **Deadlines:** none.
- **Notifications:** `SettlementDiscrepancyEscalated`, once per discrepancy event, dated by the
  report's ingestion.
- **Completes:** never. Its record of escalated events is what stops a redelivery from paging
  someone twice.

## `prepayment_chargeback`: PrepaymentChargebackProcess

Recovers a chargeback on a top-up from the customer's balance, and gives it back if the dispute is
won. A top-up funds no order, so there is no allocation to reverse and `ChargebackProcess` never
starts for one. One instance per payment, covering every dispute episode on that payment.

- **State:** `PrepaymentChargebackState`.
- **Configuration:** none.
- **Listens to:** `billing.payment.initiated`, `billing.balance.credited`, `billing.payment.disputed`,
  `billing.payment.dispute_resolved`, `billing.balance.chargeback_recovered`, `billing.balance.chargeback_recovery_restored`.
- **Routing:** scoped by payment id. Payment events use their own stream; balance events name the
  payment they are about (a credit through `CreditOrigin::prepaymentFor()`), and a credit that names
  no payment reaches nothing.
- **Facts:** none. The balance decides how much of a claim it covers, against what it actually holds.
- **Commands:** `RecoverChargeback` (customer balance) on `billing.payment.disputed`, or as soon as the
  top-up's credit names the balance if the claim came first, or when the episode ahead of it ends if
  the claim had to wait; `RestoreChargebackRecovery` (customer
  balance) when the dispute is won.
- **Deadlines:** none.
- **Notifications:** `PaymentChargedBack` on `billing.payment.disputed`, naming no order and reversing
  nothing, so `shortfall()` is the whole claim; `OverlappingTopUpClaimEscalated` for a claim made while
  an earlier one is unresolved; `TopUpClaimAwaitingBalanceEscalated` for a resolution that arrives
  while the balance is still unknown; `PaymentDisputeClosed` when an episode ends, naming no
  order and carrying the won or lost outcome.
- **Completes:** never, for the same reasons as `chargeback`.

The balance gives up what it still holds and records the rest as owed by the customer, on one
`billing.balance.chargeback_recovered` fact. It never goes negative. Credit the top-up with
`CreditOrigin::prepaymentFor($paymentId, $charge, $capture)`, carrying the payment's `correlation_id`, or the saga cannot
tell which balance to recover from. Acknowledgements are matched by payment and dispute id, so this
saga does not need the `causation_id` header.

The balance's facts and the payment's are ordered only within their own streams, so the saga allows
for either arriving first. A credit seen before `billing.payment.initiated` is remembered. A claim that
arrives while an earlier episode still awaits the balance (a win, then a fresh dispute, before the
restoration is acknowledged) is raised at once and queued in `PrepaymentChargebackState::$queued`, with its
resolution if that arrives too; it opens when the episode ahead of it ends. A resolution names no dispute, so it
is matched to the most recent claim. That is sound because a disputed payment cannot be disputed
again until it is resolved. A claim that overlaps an unresolved one would break that, so it is not
taken on: the saga raises `OverlappingTopUpClaimEscalated` instead, naming both claims, and recovers
nothing for it.

**An episode whose balance is never learned never closes on its own.** Until a `billing.balance.credited`
naming the payment arrives, a claim waits in `awaiting_balance`, because the credit may be late.
Each resolution that arrives meanwhile raises `TopUpClaimAwaitingBalanceEscalated`, and later claims
queue behind it. This is what happens to a top-up credited without `prepaymentFor()`, one never
credited, and one credited to a provider-held balance: the saga does not follow
`billing.balance.gateway_credit_pushed`, because the provider is authoritative for that credit and taking it
back needs an instruction to the provider, so recover those yourself.

---

## Notifications

Notifications are plain value objects under `JoelButcher\Billing\Core\Process\Notification`. The
core never handles them: they are the hooks where your application decides what happens next
(email the customer, open a ticket, suspend a service). Deliver each one at least once and make your
handlers idempotent.

| Notification | Emitted by | What it tells you |
|---|---|---|
| `FallbackPaymentMethodRequested` | `OrderSettlementProcess`, `AuthCaptureProcess`, `DirectDebitCollectionProcess` | A way of paying fell through before money moved; the customer needs another one. Carries the order, the amount still due and when it was raised. This is your dunning hook. |
| `ShortfallSettlementUnclaimed` | `OrderSettlementProcess` | A balance paid towards an order's claim and the payment reached a process holding no claim for it, so nothing will allocate it. Almost always a settlement stamped with the credit's correlation rather than the order's; use `ShortfallCorrelationMessageDecorator`. Raised once per fact. Carries the order, the balance, the amount and when it was raised. |
| `DirectDebitConfirmationOverdue` | `DirectDebitCollectionProcess` | A submitted collection has not confirmed within the window. An alert, not a failure. |
| `CollectionUnallocated` | `DirectDebitCollectionProcess` | A collection confirmed but your `ObligationTargetResolver` did not answer for its order, so nothing was allocated. Carries the payment, the order, the amount and when it was raised. Usually a resolver that stopped answering for an ended order. |
| `PaymentChargedBack` | `ChargebackProcess`, `PrepaymentChargebackProcess` | A chargeback's reversal has landed, or, for a top-up, the scheme has taken the money back. Carries the disputed and reversed amounts; `shortfall()` is any part the payment had no allocation to answer for. |
| `ChargebackEvidenceDue` | `ChargebackProcess` | The evidence window for a dispute has run out. |
| `PaymentDisputeClosed` | `ChargebackProcess`, `PrepaymentChargebackProcess` | A dispute episode is over and the money has finished moving. Carries the `DisputeOutcome`. |
| `RefundSettled` | `RefundProcess` | A refund has been paid out and its allocation reversed. `shortfall()` is any part the charge no longer had allocated. |
| `RefundOutcomeOverdue` | `RefundProcess` | A refund has had no outcome within its window. |
| `RefundReversalSettled` | `RefundProcess` | The provider reversed a refund after it succeeded, and what the refund took out of the allocation has been given back. Carries the refund, the order, the `refunded` amount, the amount `restored`, any `excess` recorded as an overpayment, and when it was reversed. Take `refunded` out of your refunded total and recompute the order's paid state. |
| `LenderAdvanceReturned` | `LenderAdvanceReturnProcess` | Money went back to the lender out of an advance (a clawback or a refund to the lender) and its reversals have landed, so the named orders are no longer paid for by that much. `kind` says which: after a clawback the customer still owes it, after a refund to the lender the sale was undone. `shortfall()` is any part the advance no longer had allocated. |
| `OverlappingTopUpClaimEscalated` | `PrepaymentChargebackProcess` | A top-up was charged back while an earlier claim on it was unresolved. The new claim was not taken on and nothing was recovered for it; a person needs to look. Carries both claims' dispute ids and the envelope id behind it, for deduplication. |
| `TopUpClaimAwaitingBalanceEscalated` | `PrepaymentChargebackProcess` | A claim on a top-up was resolved, but the saga still does not know which balance to recover from, so the episode can neither recover nor close. Credit the top-up with `CreditOrigin::prepaymentFor()` to let it finish. |
| `SettlementDiscrepancyEscalated` | `SettlementReconciliationProcess` | A settlement report and the ledger disagree, and a person needs to look. Carries the whole discrepancy. |

## What the sagas do not do

- **Open allocations.** Your handler opens an allocation stream for each placed order
  (`Allocation::open()`) and your `ObligationTargetResolver` tells the sagas which stream
  belongs to which order.
- **Mark orders paid, partially paid or refunded.** Your handler derives order state from allocation
  totals and calls the order's `mark*()` methods.
- **Allocate to individual lines.** Sagas allocate against the whole order. Line-level splits are
  done by calling `allocateAcrossLines()` yourself.
- **Post to the ledger.** Turning events into `Transaction`s and journal entries is your handler's
  job, using the transaction factories and posting policies.
- **React to `billing.balance.mirror_discrepancy_detected` or `billing.order.netted_to_credit`.** Route those
  yourself.
