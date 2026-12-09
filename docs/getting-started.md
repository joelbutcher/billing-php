# Getting started

In about ten minutes you will take one order from draft to paid, and on into the ledger. You need no
framework and no database: everything runs in memory, using the test doubles the package ships.

The snippets on this page are taken from
[`examples/02-pay-an-order.php`](../examples/02-pay-an-order.php) and the in-memory wiring it uses,
[`examples/support/InMemoryBilling.php`](../examples/support/InMemoryBilling.php). The test suite runs
that script, so the code here is known to work. Read along, then run it yourself. If a term is new,
the [glossary](glossary.md) has a one-line definition.

- [Install](#install)
- [What you are building](#what-you-are-building)
- [1. Wire the in-memory pieces](#1-wire-the-in-memory-pieces)
- [2. Draft and place an order](#2-draft-and-place-an-order)
- [3. Open the allocation](#3-open-the-allocation)
- [4. Start a payment and charge the card](#4-start-a-payment-and-charge-the-card)
- [5. Record the capture, as the webhook would](#5-record-the-capture-as-the-webhook-would)
- [6. Allocate the captured money](#6-allocate-the-captured-money)
- [7. Mark the order paid](#7-mark-the-order-paid)
- [8. Post to the ledger](#8-post-to-the-ledger)
- [Run it](#run-it)
- [What to read next](#what-to-read-next)

---

## Install

```bash
composer require joelbutcher/billing-core-php:^0.1
```

To run the examples, clone the repository and run `composer install` there. The examples live in
`examples/` and expect to be run from a clone: they load the clone's own `vendor/autoload.php`, so they
do not run from inside your application's `vendor/` directory.

## What you are building

```
  Order placed ─────────── amount due fixed at GBP 60.00
       │
       ▼
  Allocation opened ────── "GBP 60.00 is owed against order-1001"
       │
  Payment initiated ─► gateway charge ─► ack (a reference, not money)
       │
       ▼
  Payment captured ─────── the webhook says the money arrived
       │
       ▼
  Funding allocated ────── captured payment covers GBP 60.00 of the order
       │
       ▼
  Order marked paid ────── because the allocation is full, not because the gateway said yes
       │
       ▼
  Ledger ───────────────── placement entry + charge entry
```

Two ideas come up again and again on the way:

- **A gateway acknowledgement is not money.** It means the provider accepted the instruction and gave
  you a reference. The money is real only when the provider confirms it later, usually by webhook.
- **The allocation decides whether an order is paid.** An order is paid because enough funding has
  been allocated to it. That funding might be a card payment, customer credit or a lender advance, or
  a mix of them.

[Concepts](concepts.md) explains both in more depth.

## 1. Wire the in-memory pieces

Each context's aggregate is saved and loaded through an EventSauce repository. Every repository in
the example shares one `InMemoryMessageRepository`, one chain of message decorators and one
dispatcher. A production application wires the same pieces, just with durable storage.

That wiring lives in a class called `InMemoryBilling`, in
[`examples/support/InMemoryBilling.php`](../examples/support/InMemoryBilling.php) (the examples load it
through `bootstrap.php`). On a first read you can treat it as a black box; every piece is explained
properly in [Integration](integration.md). Three parts of it are worth knowing about now.

**One inflector for every stored class name.** Each event has a permanent name (`OrderPlaced` is
stored as `billing.order.placed`), and so do the aggregate-id types and aggregate roots, which EventSauce also
writes into stored messages. `BillingClassNames::inflector()` names all of them, and `InMemoryBilling`
builds it once and shares it.
[Integration § The class-name inflector](integration.md#the-class-name-inflector) explains it.

**A decorator chain that stamps the headers.** The sagas rely on five headers: event id, time of
recording, event type, `tenant_id` and `correlation_id`. `DefaultHeadersDecorator` comes from
EventSauce, and `EventIdMessageDecorator` and `TenantMessageDecorator` from the package. The correlation
decorator is a small class in `examples/support`, because which workflow a message belongs to is
something only your application knows.

```php
$this->decorator = new MessageDecoratorChain(
    new DefaultHeadersDecorator($this->inflector, $this->clock),
    new EventIdMessageDecorator($this->ids),
    new TenantMessageDecorator(TenantId::single()),
    new CausationMessageDecorator($this->causation),
    new CorrelationDecorator($correlationId),
);
```

`CausationMessageDecorator` adds a sixth header, `causation_id`, but only while your code applies a
command a saga issued. Nothing on this page uses it; [Concepts](concepts.md#causation) explains why
sagas need it.

`TenantId::single()` is the tenant for single-tenant applications. Tenancy lives only in the
`tenant_id` header, never in an event payload.

**A repository per aggregate**, all built the same way:

```php
return new EventSourcedAggregateRootRepository(
    $aggregateRoot,
    $this->messages,
    $this->dispatcher,
    $this->decorator,
    $this->inflector,
);
```

The clock is a `FrozenClock` and ids come from a `SequentialIdGenerator`, both from
`JoelButcher\Billing\Testing\InMemory`. `FrozenClock` is a PSR-20 clock, so the same instance stamps
the time of recording above and every timestamp the example puts on a command, read exactly with
`$billing->clock->instant()`. In production you supply any PSR-20 `Psr\Clock\ClockInterface` and
implement the `IdGenerator` port.

With that in place, the example starts like this:

```php
$billing = new InMemoryBilling();
$orders = $billing->orders();
$payments = $billing->payments();
$allocations = $billing->allocations();
$ledgers = $billing->ledgers();

$acme = Provider::fromString('acme');
$gateways = new SimpleGatewayRegistry()->register(
    SupportsInstantCharge::class,
    new FakeInstantChargeGateway($acme, $billing->clock),
);
```

Gateways are registered by **capability** (`SupportsInstantCharge`), never looked up by provider
name. `FakeInstantChargeGateway` records what it was asked to do and acknowledges by default.

## 2. Draft and place an order

```php
$orderId = OrderId::fromString('order-1001');

$order = Order::draft(
    new DraftOrder($orderId, CustomerId::fromString('cus-42'), OrderOrigin::Checkout, Currency::of('GBP')),
);
$order->addLine(new OrderLine(
    lineId: LineId::fromString('line-1'),
    externalProductRef: None(),
    description: 'Annual plan',
    quantity: 1,
    unitAmount: Money::of('50.00', 'GBP'),
    lineDiscounts: [],
    taxLines: [new TaxLine('vat_standard', 'VAT 20%', TaxTreatment::Exclusive, Money::of('10.00', 'GBP'))],
    lineTotal: Money::of('60.00', 'GBP'),
));
$order->place($billing->clock->instant());
$orders->persist($order);

$amountDue = $order->amountDue()->expect('a placed order has a frozen amount due');
```

The line is £50.00 plus £10.00 of exclusive tax. `OrderLine` checks that `lineTotal` equals quantity
times unit amount, less discounts, plus exclusive tax, and it throws if the figures disagree. The core
never calculates tax from a rate. You supply the tax amount you calculated, and the core checks that
the figures add up.

Placing the order fixes its price. `amountDue()` returns an `Option<Money>`, which is empty until the
order is placed. The `billing.order.placed` event carries the full `OrderTotals`: the amount due and the tax in
it, totalled per tax code. You will use those totals for the ledger in step 8. From here on the order
refuses changes to its lines.

## 3. Open the allocation

```php
$allocationId = AllocationId::fromString('alloc-order-1001');
$allocation = Allocation::open($allocationId, $orderId, $amountDue);
$allocations->persist($allocation);
```

The allocation records which funding sources cover which obligation, so it opens for the fixed
amount due. Opening it is your job: none of the sagas does it for you. A real application would
usually open it in a handler that reacts to `billing.order.placed`.

## 4. Start a payment and charge the card

```php
$paymentId = PaymentId::fromString('pay-1');
$card = new ExternalRef($acme, 'payment_method', 'pm_card_visa');

$payment = Payment::initiate(new InitiatePayment(
    paymentId: $paymentId,
    family: MethodFamily::Instant,
    amount: $amountDue,
    provider: $acme,
    orderId: Some($orderId),
    paymentMethod: Some(new PaymentMethodToken($card)),
));
$payments->persist($payment);

$gateway = $gateways->forCapability(SupportsInstantCharge::class, $acme);

$ack = $gateway
    ->charge(new ChargeRequest(
        amount: $amountDue,
        paymentMethod: $card,
        customer: None(),
        description: new Some('Order order-1001'),
        idempotencyKey: IdempotencyKey::fromString('charge:pay-1'),
    ))
    ->expect('the fake gateway acknowledges by default');
```

A payment is one attempt to collect money through one provider, and it names the order it means to
fund. `charge()` returns a `Result<GatewayAck, GatewayError>`. A declined card comes back as an
`Err(GatewayError)` value, not an exception. You record it with `$payment->fail(...)`, and a retry is a
new payment. [`examples/03-expected-failures.php`](../examples/03-expected-failures.php) shows that
path.

The ack is not a capture, so nothing is recorded on the payment yet.

## 5. Record the capture, as the webhook would

```php
$payment = $payments->retrieve($paymentId);
$payment->capture($amountDue, $ack->ref, 'evt_acme_0001', $billing->clock->instant());
$payments->persist($payment);
```

In production this call comes from your webhook handler. A `GatewayEventTranslator` turns the
provider's payload into a core command. The provider's own event id (`evt_acme_0001` here) is passed
to `capture()`, so if the provider delivers the same webhook twice, the payment records nothing the
second time. [`examples/06-webhook-translation.php`](../examples/06-webhook-translation.php) shows a
translator.

## 6. Allocate the captured money

```php
$allocation = $allocations->retrieve($allocationId);
$allocation->allocate(
    FundingSourceRef::capturedPayment($paymentId->value),
    $amountDue,
    FundingCapacity::exactly($amountDue),
);
$allocations->persist($allocation);
```

The captured payment becomes a funding source, matched against the order's obligation. If it offered
more than the order still owed, the allocation would cap the match and record the exact excess as an
`billing.allocation.overpayment_detected` fact for you to refund or credit. This is the one place the core
caps instead of refusing, because the money has already arrived.

`FundingCapacity::exactly($amountDue)` says the offer is the whole of the payment. When one payment
funds several orders, the capacity is what stops it funding more than it brought in; see
[Allocation](guides/allocation.md#bounding-a-source-across-obligations).

In production you do not write this step yourself. `OrderSettlementProcess` sees `billing.payment.captured`
and decides it, handing your runner an `AllocateFunding` command to apply.
[`examples/05-process-runner.php`](../examples/05-process-runner.php) shows that loop, and the
[process managers guide](guides/process-managers.md) explains what each saga decides.

## 7. Mark the order paid

```php
$allocated = $allocation->totalAllocated();
$order = $orders->retrieve($orderId);

match (true) {
    $allocated->isZero() => $order->markUnpaid(),
    $allocated->isLessThan($amountDue) => $order->markPartiallyPaid($allocated),
    default => $order->markPaid($allocated),
};

$orders->persist($order);
```

The order's paid state follows the allocation total, and your handler drives it. Zero has its own
command: an order with nothing allocated is unpaid, not partially paid. In an application this code
runs on every `billing.allocation.recorded`, and again after a chargeback takes money back. A refund is
different: it moves a paid order to `partially_refunded` or `refunded`, driven by its own notification.
The [ordering guide](guides/ordering.md#paid-state-driven-by-allocation-applied-by-you) has the exact
rule.

## 8. Post to the ledger

Two journal entries record what happened: one for the placement and one for the capture.

```php
$chart = new DefaultChartOfAccounts();
$ledgerId = LedgerId::fromString('ledger-main');
$ledger = Ledger::open($ledgerId);

$placed = $billing->log->last(OrderPlaced::class);
$placementSource = JournalSource::fromEvent('billing.order.placed:' . $orderId->value);
$placementEntry = new DefaultPlacementPolicy()
    ->postPlacement($placementSource, $placed->placedAt, $placed->totals, $chart)
    ->expect('an order with something to pay always produces a placement entry');

$ledger->recordEntry($placementSource, $placementEntry)->expect('the accounting period is open');

$captured = $billing->log->last(PaymentCaptured::class);
$charge = PaymentTransactionFactory::fromCaptured($captured, TransactionId::fromString('txn-charge-1'), $paymentId);
$chargeEntry = PostingPolicies::default()->post($charge, $chart);

$ledger->recordTransaction($charge, $chargeEntry)->expect('the accounting period is open');
$ledgers->persist($ledger);
```

`$billing->log` is a message log in `InMemoryBilling` that remembers every dispatched event. In a real
application these would be two event handlers: one reacting to `billing.order.placed`, one to
`billing.payment.captured`.

Three things this walk-through glosses over, and where to read about them:

- **Who starts the payment.** No saga does. Your checkout code initiates the payment and calls the
  gateway, as in step 4; [Integration § Taking a payment](integration.md#taking-a-payment) lists the
  steps.
- **Ids that survive a retry.** `txn-charge-1` is hard-coded here. In an application, derive ledger
  ids and journal sources from the event that triggered the posting, so a handler that runs twice
  cannot post twice; see [Integration § Choosing ids](integration.md#choosing-ids) and the
  [ledger guide](guides/ledger.md#who-posts-what).
- **How many ledgers.** One per legal entity (or per tenant) is the usual choice. A ledger holds
  every currency, and each entry balances per currency.

- **Placement.** `DefaultPlacementPolicy` takes the order's `OrderTotals` and returns
  `Option<JournalEntry>`. The option is empty only for an order that moved no money. The net amount
  goes to revenue and the tax goes to a liability account for its tax code. Tax is never booked as
  income.
- **The charge.** `PaymentTransactionFactory::fromCaptured()` turns the `billing.payment.captured` event into
  a `charge` transaction. `PostingPolicies::default()` maps it to a balanced entry using the chart of
  accounts.
- **Both record methods return a `Result`.** The error case is `ClosedAccountingPeriod`, an expected
  outcome you handle. An entry that does not balance is a programmer error instead:
  `JournalEntry::of()` throws `UnbalancedJournalEntry`.

The resulting entries:

| Entry | Side | Account | Amount |
|---|---|---|---|
| Placement | debit | `accounts_receivable` | GBP 60.00 |
| | credit | `revenue` | GBP 50.00 |
| | credit | `tax_liability:vat_standard` | GBP 10.00 |
| Charge | debit | `gateway_clearing:acme` | GBP 60.00 |
| | credit | `accounts_receivable` | GBP 60.00 |

The receivable raised at placement is cleared by the charge. The £60.00 now sits in the gateway's
clearing account until the provider pays it out, and that payout is what the
[settlement guide](guides/settlement.md) reconciles.

## Run it

```bash
php examples/02-pay-an-order.php
```

It prints a JSON summary:

```json
{
    "order_state": "paid",
    "payment_state": "captured",
    "amount_due": "GBP 60.00",
    "allocated": "GBP 60.00",
    "remaining": "GBP 0.00",
    "gateway_reference": "charge_1",
    ...
}
```

followed by the two journal entries shown above. [`examples/README.md`](../examples/README.md) lists
the other examples.

## What to read next

- [Concepts](concepts.md): the rules behind what you just did, and the mistakes they prevent.
- [Process managers](guides/process-managers.md): how `OrderSettlementProcess` makes step 6's
  decision for you in a real integration, and what the sagas leave to you, such as step 7.
- [Integration](integration.md): every port you implement for production, the saga runner, facts,
  effects and webhooks.
- [Ordering](guides/ordering.md), [Payments](guides/payments.md),
  [Allocation](guides/allocation.md) and [Ledger](guides/ledger.md): the guides for the contexts this
  walk-through touched.
