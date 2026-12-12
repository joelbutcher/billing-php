# Allocation

Allocation records which funding paid which obligation. It is the one place in the package that knows
how much of an order is actually covered, which is why an order's paid state comes from here and not
from the payment (see [concepts](../concepts.md#paid-state-comes-from-allocation-not-from-payment)).

The aggregate is `Infra\Allocation\Allocation`, one stream per order. The
interface is `Contracts\Allocation\AllocationAggregateRoot`. Every rule on this
page also has a worked scenario in [`features/allocation.feature`](../../features/allocation.feature) (plain-English scenarios, written in Gherkin and run by the test suite with Behat).

- [Opening an allocation](#opening-an-allocation)
- [Funding sources](#funding-sources)
- [Allocating, and the one place the core caps](#allocating-and-the-one-place-the-core-caps)
- [Line-level allocation](#line-level-allocation)
- [Reversing an allocation](#reversing-an-allocation)
- [Reading the totals](#reading-the-totals)
- [From allocation to order state](#from-allocation-to-order-state)
- [Dealing with an overpayment](#dealing-with-an-overpayment)
- [Who drives it](#who-drives-it)
- [Events](#events)
- [What it refuses](#what-it-refuses)

---

## Opening an allocation

Open one allocation per order, for its frozen amount due, once the order is placed:

```php
use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Infra\Allocation\Allocation;

$allocation = Allocation::open(
    AllocationId::fromString('alloc-order-1'),
    OrderId::fromString('order-1'),
    $order->amountDue()->expect('placed'),   // the obligation total
);

$allocations->persist($allocation);
```

The allocation **owns the cap**. It remembers the obligation total and works out what remains from its
own events, so a stale or duplicated funding offer can never push it past what the order owes.

The obligation total must be more than zero. An order placed at zero (a corrective document that netted
to nothing or to credit) has nothing to fund, so do not open an allocation for it. The
[ordering guide](ordering.md#zero-amount-orders) covers marking such an order paid.

Opening an allocation is your job. No saga does it. A natural place is the handler that reacts to
`billing.order.placed`, which is also where you record the order-to-allocation mapping your
`ObligationTargetResolver` will need (see [integration](../integration.md)).

## Funding sources

A `FundingSourceRef` names a unit of money coming in. Allocation compares sources by kind and reference
only; it never looks inside them, so it has no dependency on the Payments, CustomerBalance or Financing
aggregates.

| Factory | Kind (wire value) | What the reference is, when the sagas build it |
|---|---|---|
| `FundingSourceRef::capturedPayment($ref)` | `captured_payment` | the `PaymentId` of the captured payment |
| `FundingSourceRef::balanceApplication($ref)` | `balance_application` | the `CustomerBalanceId` the credit was drawn from |
| `FundingSourceRef::lenderAdvance($ref)` | `lender_advance` | the `LenderAdvanceId` of the advance |
| `FundingSourceRef::waiver($ref)` | `waiver` | your reference for the waiver, the same one its `shortfall_waiver` transaction carries |

A waiver is not money arriving. See [Waiving what an order owes](#waiving-what-an-order-owes).

`$source->key()` gives a stable string such as `captured_payment:pay-1`. You will see that key again when
your fact resolver answers "what did this source allocate to these orders?".

## Allocating, and the one place the core caps

`allocate(FundingSourceRef $source, Money $offered, FundingCapacity $capacity)` offers money to the
order. The capacity says how much of the source is still free; when the offer is the whole of a
payment, `FundingCapacity::exactly()` says so (see [Bounding a source across
obligations](#bounding-a-source-across-obligations)):

```php
use JoelButcher\Billing\Contracts\Allocation\FundingCapacity;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;

$offered = Money::of('42.00', 'GBP');
$allocation->allocate(FundingSourceRef::capturedPayment('pay-1'), $offered, FundingCapacity::exactly($offered));

$allocation->totalAllocated();   // £42.00
$allocation->remaining();        // £0.00
```

Most aggregates in the package **refuse** a request for more than is possible. Allocation is the one
exception, and it is deliberate.

If the offer is larger than what remains, the allocation applies what the order still owes and records
an `billing.allocation.overpayment_detected` event for exactly the rest:

```php
// The order owes £42.00, and the customer paid £50.00
$paid = Money::of('50.00', 'GBP');
$allocation->allocate(FundingSourceRef::capturedPayment('pay-1'), $paid, FundingCapacity::exactly($paid));

// records billing.allocation.recorded           £42.00
// and     billing.allocation.overpayment_detected £8.00

$allocation->overpaymentExcess();   // £8.00
```

Why cap here and refuse everywhere else? A captured payment has already arrived. Refusing the £50
would not send the £8 back to the customer. It would leave £50 of real money recorded against nothing.
Capping and reporting the exact excess keeps every penny accounted for and turns the surplus into a
fact you must act on.

The same happens with stale offers. Two payments of £30 each against a £42 obligation allocate £42 in
total and report £18 of overpayment across the two. If nothing remains at all, the whole offer is
reported as overpayment and nothing is allocated.

## Bounding a source across obligations

Each allocation sees only its own order, so on its own it cannot stop one £50 payment paying £30 on
each of two invoices. The `FundingCapacity` you pass is what bounds a source across every obligation
it funds. It carries two figures you resolve from your own records:

- `funded`: what the source brought in, such as the captured amount;
- `alreadyAllocated`: everything the source has offered to other obligations so far, each offer at
  its whole amount. An overpaid excess counts, because that money is now yours to refund or credit and
  is not free to allocate again.

Do not subtract a reversal. The core reverses an allocation when the money leaves: a refund paid
out, a chargeback, an advance returned to the lender. Subtracting it would free money you no longer
hold. If money comes back to you, such as a dispute you win, add it to `funded` before you offer it
again.

An offer bigger than `funded − alreadyAllocated` is refused before anything is recorded. Unlike an
overpayment, this is an instruction you can still correct, so the core refuses it rather than trimming
it:

```php
$capacity = new FundingCapacity(Money::of('50.00', 'GBP'), Money::of('30.00', 'GBP'));

$invoice2->allocate(FundingSourceRef::capturedPayment('pay-1'), Money::of('30.00', 'GBP'), $capacity);
// DomainException: Cannot allocate 30.00 GBP from funding source captured_payment:pay-1:
// only 20.00 GBP of it is unallocated.
```

The sagas pass the funding they are holding, so the check only bites on allocations you make yourself,
such as funding several invoices from one payment.

**You are responsible for serialising allocations from one source.** The capacity is checked against
the figures you pass, not reserved. Read `alreadyAllocated` under the same lock or transaction that
records the new allocation, or route a source's allocations through one queue partitioned on the
source, exactly as for [refunds against one charge](refunds.md).

## Line-level allocation

Sometimes you need to know which lines were paid for, not just how much of the order. Open the
allocation with a cap per line. The caps must add up to the obligation total and all belong to this
order:

```php
use JoelButcher\Billing\Contracts\Allocation\AllocatedAmount;
use JoelButcher\Billing\Contracts\Allocation\ObligationRef;

$orderId = OrderId::fromString('order-1');
$goods = ObligationRef::forLine($orderId, LineId::fromString('goods'));
$service = ObligationRef::forLine($orderId, LineId::fromString('service'));

$allocation = Allocation::open(
    AllocationId::fromString('alloc-order-1'),
    $orderId,
    Money::of('50.00', 'GBP'),
    new AllocatedAmount($goods, Money::of('30.00', 'GBP')),
    new AllocatedAmount($service, Money::of('20.00', 'GBP')),
);
```

An allocation opened with line caps must be funded across lines, with
`allocateAcrossLines(FundingSourceRef $source, Money $offered, FundingCapacity $capacity, AllocatedAmount ...$lines)`. Calling
`allocate()` on it is refused, and calling `allocateAcrossLines()` on an allocation without line caps
is refused too.

```php
// A £20.00 deposit, all against the goods line
$allocation->allocateAcrossLines(
    FundingSourceRef::capturedPayment('pay-1'),
    Money::of('20.00', 'GBP'),
    FundingCapacity::exactly(Money::of('20.00', 'GBP')),
    new AllocatedAmount($goods, Money::of('20.00', 'GBP')),
);

// The balance from a second source, split across both lines
$allocation->allocateAcrossLines(
    FundingSourceRef::capturedPayment('pay-2'),
    Money::of('30.00', 'GBP'),
    FundingCapacity::exactly(Money::of('30.00', 'GBP')),
    new AllocatedAmount($goods, Money::of('10.00', 'GBP')),
    new AllocatedAmount($service, Money::of('20.00', 'GBP')),
);

$allocation->allocatedToLine(LineId::fromString('goods'));     // £30.00
$allocation->allocatedToLine(LineId::fromString('service'));   // £20.00
```

Three rules apply to each call:

- **The whole offer must fit the source's capacity**, as at order level. The capacity is checked
  against the offer, not slice by slice.

- **The split must add up to exactly what the source offered.** A £50 offer split as £30 + £10 is
  refused. You are describing where the money goes, and every penny must be placed.
- **Each slice is capped at its line's remaining cap.** Anything over spills into one
  `billing.allocation.overpayment_detected` for the call, exactly as at order level. A second £20 against a goods
  line with only £10 left allocates £10 and reports £10 of overpayment.

The sagas allocate at order level only. If you use line caps, your own code issues the
`allocateAcrossLines()` calls.

## Reversing an allocation

`reverse(FundingSourceRef $source, ObligationRef $obligation, Money $amount)` undoes an allocation, for
example after a chargeback or a refund that has paid out:

```php
$allocation->reverse(
    FundingSourceRef::capturedPayment('pay-1'),
    ObligationRef::forOrder($orderId),
    Money::of('42.00', 'GBP'),
);
```

A source can only reverse **its own** net allocation to that obligation. If `pay-1` allocated £42, then
`pay-2` cannot reverse any of it, and `pay-1` cannot reverse more than £42. Reversals are instructions,
not arrivals, so here the allocation refuses rather than capping.

This per-source bound is what protects a multi-source order. Reversing a chargeback on the card
deposit can never touch what the customer's store credit or a lender's advance paid.

For a line-level allocation, pass `ObligationRef::forLine(...)`; the line's allocated total falls too.

## Waiving what an order owes

A waiver records the business choosing not to collect what an order still owes. It is a decision, so it
is not a bad debt: a `write_off` books what you tried and failed to collect as `bad_debt`, and a
`shortfall_waiver` books what you chose to give up as `waivers`. When to waive is yours to decide; the
core never waives for you.

Two things record it, and you do both under one reference:

```php
$source = FundingSourceRef::waiver('WVR-1');
$amount = Money::of('200.00', 'GBP');

// 1. Close what the order owes, so it reads as paid.
$allocation->allocate($source, $amount, FundingCapacity::exactly($amount));

// 2. Book the decision: Dr waivers / Cr accounts_receivable.
$transaction = ShortfallWaiverTransactionFactory::forWaiver(
    $transactionId, $orderId, $amount, 'WVR-1', $waivedAt,
);
```

`$orderId` is accepted so the call reads against an order. It is not recorded, so `WVR-1` is the only link
between the transaction and the order.

On a £900.00 order with £700.00 allocated, waiving £200.00 leaves `remaining()` at £0.00.

A waiver is held to what the order owes, where money that arrives is capped and the excess kept as an
overpayment:

- More than the order owes is refused with `only GBP 200.00 is owed`, not spilled. The same goes for a
  closed allocation, which owes nothing.
- A waiver in another currency, or of nothing, is refused.
- A waiver reference is one fact, for good. The same waiver again, under the same reference and for the
  same amount, records nothing, so a redelivered decision is not counted twice. The same reference for
  any other amount, or again after its allocation was reversed, is refused with
  `waiver WVR-1 was already recorded for GBP 200.00`: use a new reference for a new decision.
- Like other sources it is bounded by its `FundingCapacity`.
- It closes the order as a whole, so `allocateAcrossLines()` refuses it, and an order with a line
  breakdown cannot be waived through `allocate()` either.

A waiver does not relieve tax. Its tax stays owed, as for a write-off.

## Closing an allocation

When the order ends, cancelled or expired, `close()` records `billing.allocation.closed`. A closed
allocation takes no more funding: every later offer, at order or line level, is recorded whole as
`billing.allocation.overpayment_detected`. The money has still reached the merchant, so it becomes a fact you
dispose of like any other overpayment, rather than paying an order that no longer exists.

What was already allocated stays allocated. `remaining()` still reports the total less what is
allocated, and `reverse()` still works, so a chargeback on money the order took before it ended is
handled as usual. Winning that dispute afterwards restores the money as an overpayment, since the
order can no longer take it. Offers past a source's capacity are still refused. Closing a closed allocation
records nothing.

`OrderSettlementProcess` closes the allocation for you, with a `CloseAllocation` command, when it sees
`billing.order.cancelled` or `billing.order.expired`. A completed or refunded order's allocation stays open.
The closure is a fact on the allocation's own stream, so the order of facts on that stream decides
what counts, whichever saga or source the money comes from: money recorded before
`billing.allocation.closed` still counts against the order, and money offered after it is an
overpayment. The close is a saga command, so money allocated between the order ending and the close
landing still counts against the ended order.

## Reading the totals

| Method | Returns |
|---|---|
| `order()` | the `OrderId` this allocation is for |
| `obligationTotal()` | the amount it was opened with |
| `totalAllocated()` | everything allocated, less everything reversed |
| `remaining()` | `obligationTotal() - totalAllocated()` |
| `allocatedToLine(LineId)` | net allocated to one line (zero for an order-level allocation) |
| `overpaymentExcess()` | the cumulative excess reported by `billing.allocation.overpayment_detected` |
| `isClosed()` | whether `close()` has been recorded |

These read the aggregate's own state, so they are only available once you have retrieved it. For
queries across many orders, project the `billing.allocation.*` events into your own read model.

## From allocation to order state

The allocation records facts and nothing more. It does not tell the order it is paid. Your handler
does: it reads `totalAllocated()` and calls `markPaid()`, `markPartiallyPaid()` or `markUnpaid()` on the
order. Run it on `billing.allocation.recorded`, and after a chargeback or finance clawback, but **not** on every
`billing.allocation.reversed`: a refund also reverses allocation, and its order state comes from
`RefundSettled`. The [ordering guide](ordering.md#paid-state-driven-by-allocation-applied-by-you) has the
handler, the full rule and why zero needs its own branch.

## Dealing with an overpayment

`billing.allocation.overpayment_detected` is money the merchant holds that no obligation accounts for. Nothing in
the core disposes of it for you. Besides a capture larger than the order, it is how these arrive:

- an `instant` or `recurring` payment that names an order which is already paid, for example a second
  card payment for the same order;
- a dispute won after the customer paid the order again. The saga re-allocates the disputed payment,
  but the customer's second payment already filled the order;
- any money that reaches an order after it was cancelled or expired, such as a direct debit that
  confirms days later. Its allocation is closed, so the whole amount is an overpayment.

The usual choices are:

- **Refund it.** Request a refund of the excess against the original charge (see
  [refunds](refunds.md)).
- **Keep it as credit.** Credit the customer's balance with `CreditOrigin::of(CreditSource::Overpayment)`
  (see [customer balance](customer-balance.md)). The ledger posts this as a `balance_credit`:
  `Dr accounts_receivable / Cr customer_balance:internal`.

Whichever you choose, react to the event rather than to the gateway: the event carries the exact excess
and the source it came from.

## Who drives it

| Operation | Usually issued by |
|---|---|
| `open()` | you, on `billing.order.placed` with a positive amount due |
| `allocate()` for a captured payment, a balance application or a lender advance | the sagas, as an `AllocateFunding` command: `OrderSettlementProcess` for most funding, `AuthCaptureProcess` and `DirectDebitCollectionProcess` for their collections, `LenderAdvanceProcess` for a lender's advance, and `ChargebackProcess` to re-allocate a dispute that was won |
| `reverse()` | the sagas, as a `ReverseAllocation` command: `ChargebackProcess` when a dispute opens, `RefundProcess` once a refund has paid out, `LenderAdvanceReturnProcess` when money goes back to a lender |
| `close()` | `OrderSettlementProcess`, as a `CloseAllocation` command, when the order is cancelled or expires |
| `allocateAcrossLines()` | you |
| marking the order paid, partially paid or unpaid | you |

The command DTOs (`OpenAllocation`, `AllocateFunding`, `AllocateFundingAcrossLines`,
`ReverseAllocation`, `CloseAllocation`) live in `Core\Allocation\Command`. Each carries the `AllocationId` it targets.
Your command handler retrieves the allocation and makes the matching call. To find the `AllocationId`
for an order, the sagas ask your `ObligationTargetResolver`, which returns an `ObligationTarget` per
order (allocation id, order id and amount).

## Events

| Event name | Class | Recorded when |
|---|---|---|
| `billing.allocation.opened` | `AllocationOpened` | `open()` |
| `billing.allocation.recorded` | `AllocationRecorded` | funding is applied to the order or to a line |
| `billing.allocation.overpayment_detected` | `AllocationOverpaymentDetected` | an offer exceeds what remains |
| `billing.allocation.reversed` | `AllocationReversed` | `reverse()` |
| `billing.allocation.closed` | `AllocationClosed` | `close()` |

Event classes live in `Core\Allocation\Event`.

## What it refuses

Every refusal is a `DomainException` thrown before anything is recorded.

| Refusal | Why |
|---|---|
| Opening with a zero or negative total | There is nothing to fund. |
| Line caps that do not add up to the total, target the same line twice, or belong to another order | The breakdown must describe exactly this obligation. |
| Allocating or reversing zero or a negative amount | Nothing would move. |
| Funding in a different currency from the obligation | One obligation, one currency. |
| `allocate()` on an allocation with line caps, or `allocateAcrossLines()` on one without | Pick one way to fund an order and stick to it. |
| A line split that does not add up to the amount offered | Every penny offered must be placed somewhere. |
| An offer bigger than its `FundingCapacity` has left, or in another currency | One source cannot fund more than it brought in, across every obligation. |
| A split targeting a line outside the breakdown | That line is not part of this obligation. |
| A waiver of more than the order still owes, in another currency, or of nothing | A waiver closes what is owed; it is never capped and spilled like money arriving. |
| Reversing more than the source allocated to that obligation | A source can only undo its own money. |
