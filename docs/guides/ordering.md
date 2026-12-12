# Ordering

An order is the customer's commitment: what they are buying, what it costs, and the tax inside that
cost. You draft it, add lines and discounts, and place it. Placing it freezes the price. From then on
the order only changes state, as funding arrives, is reversed, or is refunded.

The aggregate is `Infra\Ordering\Order`, and the interface your handlers
depend on is `Contracts\Ordering\OrderAggregateRoot`. Every rule on this
page also has a worked scenario in [`features/ordering.feature`](../../features/ordering.feature) (plain-English scenarios, written in Gherkin and run by the test suite with Behat).

- [A first order](#a-first-order)
- [The lifecycle](#the-lifecycle)
- [Kinds of order](#kinds-of-order)
- [Lines](#lines)
- [Discounts](#discounts)
- [Placing an order](#placing-an-order)
- [Corrective documents and credit](#corrective-documents-and-credit)
- [Deadlines, suspension, expiry and cancellation](#deadlines-suspension-expiry-and-cancellation)
- [Paid state: driven by allocation, applied by you](#paid-state-driven-by-allocation-applied-by-you)
- [Refunded state](#refunded-state)
- [Events](#events)
- [What it refuses](#what-it-refuses)

---

## A first order

```php
use Brick\DateTime\Instant;
use Brick\Money\Currency;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ordering\DiscountKind;
use JoelButcher\Billing\Contracts\Ordering\DiscountSnapshot;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Ordering\TaxLine;
use JoelButcher\Billing\Contracts\Ordering\TaxTreatment;
use JoelButcher\Billing\Contracts\Shared\CustomerId;
use JoelButcher\Billing\Core\Ordering\Command\DraftOrder;
use JoelButcher\Billing\Infra\Ordering\Order;

use function Superscript\Monads\Option\None;

$order = Order::draft(new DraftOrder(
    orderId: OrderId::fromString('order-1'),
    customerId: CustomerId::fromString('cus-1'),
    origin: OrderOrigin::Checkout,
    currency: Currency::of('GBP'),
));

// 1 x £100.00, plus £20.00 tax on top = £120.00
$order->addLine(new OrderLine(
    lineId: LineId::fromString('line-1'),
    externalProductRef: None(),
    description: 'Annual plan',
    quantity: 1,
    unitAmount: Money::of('100.00', 'GBP'),
    lineDiscounts: [],
    taxLines: [new TaxLine('vat_standard', 'VAT', TaxTreatment::Exclusive, Money::of('20.00', 'GBP'))],
    lineTotal: Money::of('120.00', 'GBP'),
));

$order->applyDiscount(new DiscountSnapshot(None(), 'WELCOME10', DiscountKind::Fixed, Money::of('10.00', 'GBP')));

$order->place(Instant::of(1_750_000_000));

$order->amountDue()->expect('placed');   // £110.00: £90.00 revenue + £20.00 tax
```

[`examples/01-place-an-order.php`](../../examples/01-place-an-order.php) runs a version of this end to
end, including persisting the order and replaying it from its events.

## The lifecycle

`Contracts\Ordering\OrderState` has nine cases:

```
  drafted ──place()──► placed ──► partially_paid ──► paid ──► completed
                                                      │           │
                                                      ├───────────┴──► partially_refunded ──► refunded
                                                      └──────────────► refunded

  Side exits:  drafted, placed          ── cancel() ──────────► cancelled
               placed, partially_paid   ── expire() ──────────► expired
  Going back:  partially_paid, paid,
               partially_refunded       ── markUnpaid() ──────► placed
               paid, partially_refunded ── markPartiallyPaid() ► partially_paid
               refunded, partially_refunded ── markPaid() ─────► paid   (a refund the provider reversed)
               refunded                 ── markPartiallyPaid() ► partially_paid
```

The allowed moves:

| From | To |
|---|---|
| `drafted` | `placed`, `cancelled` |
| `placed` | `partially_paid`, `paid`, `cancelled`, `expired` |
| `partially_paid` | `partially_paid`, `paid`, `expired`, and back to `placed` via `markUnpaid()` |
| `paid` | `partially_paid`, `partially_refunded`, `refunded`, `completed`, and back to `placed` via `markUnpaid()` |
| `partially_refunded` | `partially_refunded`, `refunded`, `partially_paid`, `paid`, and back to `placed` via `markUnpaid()` |
| `refunded` | `paid`, `partially_paid` |
| `completed` | `partially_refunded`, `refunded` |
| `cancelled`, `expired` | nothing: these are final |

A refunded order moves again only when a refund the provider reversed gives its allocation back: the
order follows the allocation, as it does after a won dispute.

`OrderState::isLive()` is true for `placed` and `partially_paid`, the two states settlement can still
act on.

There is no `unpaid` state. An order that was funded and then fully reversed goes back to `placed`,
with its amount due untouched. The difference between "never funded" and "funded, then reversed" lives
in the event stream (`billing.order.marked_unpaid`), not in a separate state your read models would have to
treat as equivalent.

## Kinds of order

The `OrderOrigin` you draft with says what kind of document this is. The split that matters is
between documents that start a fresh commitment and documents that correct an existing one
(`OrderOrigin::isCorrective()`):

| Origin | Wire value | Corrective? | Typical use |
|---|---|---|---|
| `Checkout` | `checkout` | no | A basket the customer priced and committed to. |
| `QuoteAccepted` | `quote_accepted` | no | A quote the customer accepted. |
| `Manual` | `manual` | no | A sale keyed in by staff: a phone order, a back-office booking. |
| `RecurringInvoice` | `recurring_invoice` | yes | A billing-cycle invoice from a subscription, proration and all. |
| `Adjustment` | `adjustment` | yes | A change part-way through an existing commitment, such as a contract amendment or a plan change. |
| `CreditNote` | `credit_note` | yes | A document that only reduces a prior commitment: a return, a price reduction. |

Only corrective documents may carry negative lines or credit lines, and only they can
[net to credit](#corrective-documents-and-credit). A negative line on a checkout basket is a pricing
bug, not a credit, and is refused.

## Lines

An `OrderLine` is a frozen money fact you supply. The core never recomputes your prices or derives tax
from a rate. What it does do is check that your numbers agree with each other:

```
lineTotal = quantity × unitAmount − line discounts + exclusive tax
```

```php
new OrderLine(
    lineId: LineId::fromString('line-2'),
    externalProductRef: None(),          // Option<ExternalRef>, e.g. your catalogue's product id
    description: 'Gift wrap',
    quantity: 2,                         // a whole number, at least 1
    unitAmount: Money::of('20.00', 'GBP'),
    lineDiscounts: [new DiscountSnapshot(None(), 'BUNDLE', DiscountKind::Fixed, Money::of('2.00', 'GBP'))],
    taxLines: [new TaxLine('vat_standard', 'VAT', TaxTreatment::Exclusive, Money::of('7.60', 'GBP'))],
    lineTotal: Money::of('45.60', 'GBP'),   // 2 × 20.00 − 2.00 + 7.60
);
```

Things to know:

- **Quantities are integers.** There is no fractional or metered quantity. Rate usage first, then
  bill the result as a line.
- **`TaxTreatment` decides whether tax is added.** `Exclusive` tax sits on top of the subtotal and is
  added to reach the line total. `Inclusive` tax is already inside the subtotal and adds nothing, but
  it can never be larger than the line total it sits in.
- **A `TaxLine` has a `code` and a `label`.** The `code` (`vat_standard`) is permanent: the ledger keeps one
  tax liability account per code (`tax_liability:vat_standard`). The `label` is display text only.
- **Everything shares the order's currency.** Lines, discounts and tax in another currency are refused.
- **Lines can be removed or adjusted while drafted.** `removeLine(LineId)` and `adjustLine(OrderLine)`
  (same line id, new contents). Adding a line id that already exists is refused; use `adjustLine()`.

### Credit lines

On a corrective document you can credit a line that was charged on an earlier order, with
`creditLine()` on `OrderAggregateRoot` (or the `CreditOrderLine` command your handler translates). You
supply the credit's tax, as for any other line, and the order refuses a credit the original line cannot
bear:

- a net above what the line has left to credit;
- tax under a code the line never bore, a code named twice, or tax below zero;
- more tax under a code than that code has left;
- a credit that clears the line's net but leaves tax under any code. The last credit must close every
  code, so no line ends with a penny of tax that nothing can take back.

A partial credit may leave a code out, which credits none of its tax.

The original order is the one record of what has been credited against each of its lines. Read the
line's position from it, build the credit note, then record the relief on the original before you persist
anything:

```php
use JoelButcher\Billing\Contracts\Ordering\RelievingDocument;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;

$original = $orders->retrieve(OrderId::fromString('order-1'));
$lineId = LineId::fromString('line-1');
$creditLine = LineId::fromString('cn-line-1');
$relievedBy = RelievingDocument::creditNote($creditNoteId, $creditLine);

// 1. Read the position: what the line was charged, net and per tax code, less every credit
//    note and refund already recorded against it. Passing the note leaves out any relief this
//    note already recorded, so a retried handler reads the same position as the first attempt.
$position = $original->creditPosition($lineId, $relievedBy);

// 2. Build the credit note in memory. Its own checks run against the position.
$net = Money::of('40.00', 'GBP');
$taxes = [new TaxTotal('vat_standard', Money::of('8.00', 'GBP'))];
$creditNote->creditLine($creditLine, $position, $net, $taxes, 'Partial return');
$creditNote->place($now);
// adds a line of -£40.00 net and -£8.00 tax

// 3. Record the relief on the original, and persist it first. The original refuses a relief the
//    line cannot bear, counting every relief already recorded, and a stale version fails here.
$original->recordLineCredit($lineId, $net, $taxes, $relievedBy);
$orders->persist($original);

// 4. Then persist the credit note.
$orders->persist($creditNote);
```

`$relievedBy` names the note and its own credit line, and identifies the relief: a note with two
credit lines against one original line records two reliefs, one per credit line.

Two notes built from one stale read each pass their own check, but the original refuses the second: it
records `billing.order.line_credited` for each relief and checks every new one against all of them.

Do steps 3 and 4 in one database transaction where you can. Where you cannot, a failure between them is
an ordinary failure (a crash, a lost connection), not only broken wiring. Retry the whole handler: the
original recognises a relief it has already recorded under the same identity, with the same figures,
and records nothing, and step 1 reads the position as it stood before. The same identity with
different figures throws `InvalidArgumentException`, because two reliefs cannot share one identity.

If your rule is to credit tax at the rate the original line was charged, `$position->taxFor($net)`
works that out, and returns each code's exact remainder for the credit that clears the line. The core
never calls it; the tax on the credit is whatever you pass.

```php
$net = Money::of('40.00', 'GBP');
$creditNote->creditLine(LineId::fromString('cn-line-1'), $position, $net, $position->taxFor($net), 'Partial return');
```

A refund that states tax relieves the line the same way, through `recordLineCredit()` with
`RelievingDocument::refund($refundId, $lineId)`. See [Refunds](refunds.md#refunding-a-taxed-supply).

`creditPosition()` and `recordLineCredit()` refuse an order that was never placed, an order that was
cancelled or expired, a line it does not have, and a credit line of an earlier document, which has
nothing on it to credit.

## Discounts

`applyDiscount(DiscountSnapshot)` applies an order-level discount. Like a line, it is a frozen amount
you supply; `DiscountKind` (`Percentage` or `Fixed`) only records how you worked it out.

An order-level discount comes off **revenue, never off tax**. An order of £100.00 plus £20.00 of tax,
discounted by £10.00, is due £110.00: £90.00 revenue and the full £20.00 still owed to the tax
authority. If you want the tax to fall with the discount, discount the line instead and restate its
`TaxLine`. The core will check your arithmetic, but it will not re-apportion tax for you.

A discount can only reduce what the order charges. Placement refuses discounts that add up to more
than the order's charge lines allow, on every kind of order. Each charge line allows the lesser of its
net of tax and its total, and a credit line allows nothing, so the credit a document raises never
exceeds what its credit lines return. Cap a discount, and decide what is forfeited, before you apply it.

[Discounts and gift cards](discounts-and-gift-cards.md) shows how to spread a promotion across a
basket, cap it, and recompute the tax on each item.

## Placing an order

`place(Instant $placedAt)` freezes the price and records `billing.order.placed`. The event carries
`OrderTotals`: the gross `amountDue` and the tax inside it, totalled per code. `netOfTax()` gives the
revenue.

```php
$order->place($placedAt);

$order->state();                        // OrderState::Placed
$order->amountDue();                    // Some(Money) once placed, None() before
```

`OrderTotals` is exactly what the ledger needs to post the placement: debit receivables with the
gross, credit revenue with the net, and credit each tax code's liability. See
[the ledger guide](ledger.md).

Placing is refused if the order has no lines, is not drafted, carries discounts larger than its
charges, or leaves revenue below zero (tax larger than the amount due).

## Corrective documents and credit

A corrective document can mix charges and credits. If the charges win, it places like any other order
with a positive amount due:

```
recurring invoice:  upgrade charge £30.00  +  unused-time credit −£12.00  =  £18.00 due
```

If the credits win, the document **places at zero and raises the excess as credit** owed back to the
customer. You will see two events, always in this order: `billing.order.placed` with a zero amount due, then
`billing.order.netted_to_credit` with the excess.

```
recurring invoice:  small charge £30.00  +  large credit −£42.00  →  £0.00 due, £12.00 credit
```

```php
$invoice->place($placedAt);

$invoice->amountDue()->expect('placed');          // £0.00
$invoice->netCredit()->expect('netted');          // OrderTotals: £12.00 owed back, plus its tax per code
```

Every tax code the document carried lands on exactly one of the two events. Usually that is the
credit: the placement carries no codes, and the credit carries the tax to relieve when you hand the
credit back. The exception is a credit that would relieve more tax than it is worth (a taxed credit
outweighing an exempt charge). Then the placement keeps the codes and posts the relief itself, and the
credit carries no tax.

**Nothing in the core consumes `billing.order.netted_to_credit`.** Until you react to it, the credit owed to
the customer is not booked anywhere, and any tax on it is not relieved. The usual response is to
credit the customer's balance and post a credit-note transaction built by
`CreditNoteTransactionFactory::forNettedCredit()`. [The ledger guide](ledger.md#a-corrective-document-that-nets-to-credit)
walks through it.

A fresh sale never nets to credit. On a corrective document the credit never exceeds what its credit
lines return: a discount larger than the charges is refused at placement, not converted into money
owed to the customer.

## Deadlines, suspension, expiry and cancellation

These commands are normally issued by `OrderSettlementProcess`, not called by hand. They are still
ordinary commands, so you can call them from your own flows.

| Method | What it does | Allowed when |
|---|---|---|
| `setPaymentDeadline(DeadlineId, Instant)` | Records when the order must be paid by. The saga resets it as funding arrives. | placed or partially paid |
| `suspendSettlement()` | Pauses collection, for example while a finance application is being decided. | placed or partially paid, not already suspended |
| `resumeSettlement()` | Resumes collection. | placed or partially paid, currently suspended |
| `expire(Instant)` | The deadline passed without full payment. | placed or partially paid |
| `cancel()` | The customer or merchant called it off. | drafted or placed (nothing allocated yet) |
| `complete()` | Marks a paid order as finished (fulfilled, or the term ended). | paid |

`isSettlementSuspended()`, `paymentDeadlineId()` and `paymentDeadlineAt()` read the current values.

## Paid state: driven by allocation, applied by you

An order is paid because funding was **allocated** to it (see [concepts](../concepts.md)). The order
does not watch allocations itself, and no saga marks it paid. Your own handler does that: read the
allocation's total and call the order command that matches.

**When to run it.** Run the handler:

- on every `billing.allocation.recorded` (funding arrived), except on an order in a refund state, which
  has nothing left to collect;
- after a **chargeback**, or a **clawback** by a lender, has taken funding back. The `PaymentChargedBack`
  notification, and `LenderAdvanceReturned` with `kind` `AdvanceReturnKind::Clawback`, tell you the
  reversals have landed. A partially refunded order falls back to `partially_paid` or `placed` here,
  because the chargeback took what it still held;
- after a lender's **early ending** that leaves something owed again: `LenderAdvanceEndingReturned` with
  a positive `owedAgain`. Count its `undone` into the refunded total first (see
  [Refunded state](#refunded-state)), then run the handler;
- after a **refund the provider reversed** has given its allocation back: `RefundReversalSettled`.
  Take the refund out of your refunded total first. A refunded or partially refunded order then moves to
  `paid`, or a refunded one to `partially_paid` if only part came back;
- when a refund settles against an order that is only **partially paid** (see below).

Do **not** run it on every `billing.allocation.reversed`. A refund reverses allocation too, and recomputing
paid state at that point would move a paid order to `partially_paid`. The order would then refuse
`markPartiallyRefunded()`, because refund states are reached only from `paid` or `completed`. Refunded
state comes from the `RefundSettled` notification instead, from `LenderAdvanceReturned` with `kind`
`AdvanceReturnKind::RefundToLender`, and from the `undone` of `LenderAdvanceEndingReturned` (see
[Refunded state](#refunded-state)).

**A refund of a partially paid order takes its funding back.** A refund is a cash movement, and reducing
what is owed is a credit note's job. An order that was never paid in full has no refund state: when a
refund settles against it, recompute paid state from the allocation, so the order stays `partially_paid`
or falls back to `placed`. What it owes stands until a credit note reduces it.

**After a chargeback or a clawback.** The handler marks the order partially paid or unpaid, as above.
Nothing else needs to reopen: `OrderSettlementProcess` keeps following `instant` and `recurring`
payments that name the order until the order is completed, refunded, expired or cancelled. When the
customer pays what is left, the saga allocates the capture, Allocation caps it at what the order owes,
and the `billing.allocation.recorded` that follows runs this handler, which moves the order back to `paid`. Both
`partially_paid → paid` and `placed → paid` are allowed. Calling `complete()` on a fulfilled order is
what closes its settlement process. The payment deadline is not re-armed after a fall-back, so if the
customer never pays again, expire the order yourself; that closes the settlement process too. A
partially paid order cannot be cancelled: cancelling is available only once a full reversal has put
the order back to `placed`.
Stored credit you apply to the order at this point is yours to allocate with `AllocateFunding`: the
saga allocates only its own balance draw once the order has been paid.

```php
// $allocation is the order's Allocation, $order the Order
$allocated = $allocation->totalAllocated();
$due = $order->amountDue()->expect('an allocated order has been placed');

match (true) {
    $allocated->isZero()          => $order->markUnpaid(),
    $allocated->isLessThan($due)  => $order->markPartiallyPaid($allocated),
    default                       => $order->markPaid($allocated),
};
```

**Branch on zero.** `markPartiallyPaid()` refuses an amount of zero. An order with nothing allocated
is unpaid, not partially paid, and it has its own command. A handler that always calls
`markPartiallyPaid()` with whatever total it computed will hit a `DomainException` the first time a
chargeback reverses an order to nothing. `markUnpaid()` takes no amount: the frozen amount due already
says what is owed.

The amount you pass is checked against the frozen amount due:

- `markPaid($amount)` needs `$amount` to equal the amount due **exactly**.
- `markPartiallyPaid($amount)` needs it to be more than zero and less than the amount due.

Allocation caps funding at the obligation, so the total you read from the allocation never exceeds the
amount due. Apply allocation events in the order they were recorded. A handler that processes them out of order
will happily record a stale state, for example marking a paid order partially paid from an old total.

### Zero-amount orders

An order placed with nothing to pay (a corrective document that netted to zero or to credit) is settled
at placement. Nothing ever allocates to it: an allocation cannot even be opened for a zero total, and
`OrderSettlementProcess` arms no deadline and draws no balance for it. So your allocation-driven
handler never sees it, and it stays `placed`.

If your read model needs such an order to show as `paid`, mark it with nothing, on its `billing.order.placed`:

```php
$order->markPaid(Money::zero('GBP'));   // a zero allocation against a zero amount due is accepted
```

## Refunded state

Refund state is driven by your handler too. Money is given back to the customer in two ways:

- a refund, through the `RefundSettled` notification that `RefundProcess` raises once the money has gone
  back and its allocation has been reversed (see [the refunds guide](refunds.md));
- a lender's advance refunded to the lender, through `LenderAdvanceReturned` with `kind`
  `AdvanceReturnKind::RefundToLender`. It names the orders, not a figure per order: what each order gave
  back is `funded()`, less what its allocation still holds, less what you have already counted;
- the part of a lender's early ending that undid the sale, through `LenderAdvanceEndingReturned`. Its
  `undone` goes to the refunded total, and a positive `owedAgain` means the customer owes that again, so
  recompute paid state as after a clawback. Count `undone` first, while the order is still paid:
  recomputing first would move it to `partially_paid`, and `markPartiallyRefunded()` would then refuse it.
  `undone` is one figure for the whole ending, so when one advance pays several orders, splitting it
  across them is yours.

Keep a running refunded total per order, counting each refund once, and call, with that total:

- `markPartiallyRefunded(Money $refunded)`: more than zero, less than what the order was funded, and more
  than the total it last recorded;
- `markRefunded(Money $refunded)`: exactly what the order was funded.

Refund states are reached from `paid` and from `completed`. Call `markPartiallyRefunded()` on every
partial refund, each time with the new running total, and `markRefunded()` when the total reaches
`funded()`. The order reads back both figures: `funded()` is what it has been funded in all, which a
refund is bounded by, and `refunded()` is the total it last recorded.

A total that does not grow throws, so count each refund once and skip the call when the total is no
more than `refunded()`, as a redelivered notification would leave it. If the order is only partially
paid, a refund takes its funding back instead (see [above](#paid-state-driven-by-allocation-applied-by-you)),
and that funding reversal does not count towards the refunded total.

A refund the provider reverses leaves the total too. Take it out of your running total, as the
[refunds guide](refunds.md#a-refund-the-provider-reverses) says, and run your paid-state handler. When it
marks a refunded or partially refunded order paid or partially paid again, the order counts the
allocation that came back as no longer refunded, so `refunded()` drops by that much and `funded()` stays
as it was.

```php
// on RefundSettled, LenderAdvanceReturned with AdvanceReturnKind::RefundToLender, or the undone of LenderAdvanceEndingReturned
if (in_array($order->state(), [OrderState::Placed, OrderState::PartiallyPaid], true)) {
    $recomputePaidState($order);   // a funding reversal: not counted as refunded
    return;
}

$refundedTotal = $refundedSoFar->plus($givenBack);   // your running total, each refund counted once
$funded = $order->funded()->expect('a refunded order was funded');

if (!$refundedTotal->isGreaterThan($order->refunded()->unwrapOr(Money::zero('GBP')))) {
    return;                        // already recorded, such as a redelivered notification
}

$refundedTotal->isEqualTo($funded)
    ? $order->markRefunded($refundedTotal)
    : $order->markPartiallyRefunded($refundedTotal);
```

## Events

| Event name | Class | Recorded when |
|---|---|---|
| `billing.order.drafted` | `OrderDrafted` | `draft()` |
| `billing.order.line_added` | `OrderLineAdded` | `addLine()` |
| `billing.order.credit_line_added` | `OrderCreditLineAdded` | `creditLine()` |
| `billing.order.line_removed` | `OrderLineRemoved` | `removeLine()` |
| `billing.order.line_adjusted` | `OrderLineAdjusted` | `adjustLine()` |
| `billing.order.discount_applied` | `OrderDiscountApplied` | `applyDiscount()` |
| `billing.order.placed` | `OrderPlaced` | `place()` |
| `billing.order.netted_to_credit` | `OrderNettedToCredit` | `place()`, straight after `billing.order.placed`, when a corrective document's credits win |
| `billing.order.payment_deadline_set` | `OrderPaymentDeadlineSet` | `setPaymentDeadline()` |
| `billing.order.settlement_suspended` | `OrderSettlementSuspended` | `suspendSettlement()` |
| `billing.order.settlement_resumed` | `OrderSettlementResumed` | `resumeSettlement()` |
| `billing.order.expired` | `OrderExpired` | `expire()` |
| `billing.order.cancelled` | `OrderCancelled` | `cancel()` |
| `billing.order.marked_partially_paid` | `OrderMarkedPartiallyPaid` | `markPartiallyPaid()` |
| `billing.order.marked_paid` | `OrderMarkedPaid` | `markPaid()` |
| `billing.order.marked_unpaid` | `OrderMarkedUnpaid` | `markUnpaid()` |
| `billing.order.marked_partially_refunded` | `OrderMarkedPartiallyRefunded` | `markPartiallyRefunded()` |
| `billing.order.marked_refunded` | `OrderMarkedRefunded` | `markRefunded()` |
| `billing.order.completed` | `OrderCompleted` | `complete()` |
| `billing.order.line_credited` | `OrderLineCredited` | `recordLineCredit()` on the original order |

Event classes live in `Core\Ordering\Event`. The full catalogue for every context is in
[reference/event-names.md](../reference/event-names.md).

## What it refuses

Every refusal is a `DomainException` thrown before anything is recorded, so a refused command leaves
the order exactly as it was. Value objects (`OrderLine`, `TaxLine`, `DiscountSnapshot`) throw
`InvalidArgumentException` from their constructors instead.

| Refusal | Why |
|---|---|
| Adding, removing or adjusting a line, or applying a discount, once placed | Pricing is frozen at placement. |
| A negative line on a checkout, quote or manual order | A fresh sale has nothing to correct; a negative line there is a pricing bug. |
| A credit line on a non-corrective order, or for more than the original line has left | A credit can only reverse what was charged. |
| `recordLineCredit()` or `creditPosition()` on an order never placed, for a line it does not have, or for a credit line | Only a charged line of a placed order has anything to relieve. |
| `recordLineCredit()` or `creditPosition()` on a cancelled or expired order | An order called off before it was paid supplied nothing a credit could reverse. |
| `recordLineCredit()` for more than the line has left, counting every relief already recorded | One record per line, so no two documents relieve the same net or tax. |
| A line, discount or allocation in another currency | One order, one currency. |
| Placing with no lines, or placing twice | There is nothing to price, or the price is already frozen. |
| Placing a fresh sale whose discount exceeds the basket | Nobody can owe a negative amount. |
| A discount that leaves revenue below zero | The placement entry would have to post negative revenue. |
| `markPartiallyPaid()` with zero, or with the full amount | Zero is `markUnpaid()`; the full amount is `markPaid()`. |
| `markPaid()` with anything other than the exact amount due | Paid means fully funded, no more and no less. |
| `markUnpaid()` on an order that is not paid or partially paid | There is no allocation to reverse. |
| Cancelling a partially paid or paid order | Money has been allocated; reverse or refund it first. |
| `markPartiallyRefunded()` or `markRefunded()` on a partially paid order | A refund there takes funding back; recompute paid state instead. |
| A partial refund total that is no more than the last one recorded | The refunded total only grows. |
| Setting a deadline, suspending or resuming on an order that is not live | Settlement has nothing left to act on. |

Assert refusals in your tests with `AggregateScenario::thenFailsWith()`, passing part of the message
so you know which guard fired. It also checks that nothing was recorded:

```php
use DomainException;
use JoelButcher\Billing\Testing\Scenario\AggregateScenario;

AggregateScenario::for(Order::class, OrderId::fromString('order-1'))
    ->given(
        new OrderDrafted(CustomerId::fromString('cus-1'), OrderOrigin::Checkout, Currency::of('GBP')),
        new OrderLineAdded($line),
        new OrderPlaced(new OrderTotals(Money::of('100.00', 'GBP'), []), Instant::of(1_750_000_000)),
    )
    ->when(static fn (Order $order) => $order->addLine($anotherLine))
    ->thenFailsWith(DomainException::class, 'lines are frozen once placed');
```

See [testing](../testing.md) for the rest of the scenario DSL.
