# Refunds

A **refund** sends money back against a charge that was captured. It is the outbound sibling of a
payment: requested, handed to the gateway, then succeeded or failed. Only a refund that succeeds produces
a ledger transaction.

A refund can go two ways:

- **Back through the gateway** that took the money. The provider has to accept the instruction, and the
  outcome arrives later.
- **Onto the customer's stored balance.** No provider is involved, so the refund settles straight away
  and the money becomes credit the customer can spend.

Both routes go through the same aggregate, so both count towards the same cumulative cap. Every rule
on this page also has a worked scenario in [`features/refunds.feature`](../../features/refunds.feature) (plain-English scenarios, written in Gherkin and run by the test suite with Behat).

## Requesting a refund

`Refund::request()` returns a `Result`. Going over the refundable amount is an expected
outcome, so it comes back as a value rather than an exception.

```php
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ports\Gateway\RefundReason;
use JoelButcher\Billing\Contracts\Refunds\ChargeRefundability;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Refunds\RefundRejection;
use JoelButcher\Billing\Contracts\Refunds\RefundRoute;
use JoelButcher\Billing\Contracts\Refunds\RefundedCharge;
use JoelButcher\Billing\Core\Refunds\Command\RequestRefund;
use JoelButcher\Billing\Infra\Refunds\Refund;

$result = Refund::request(new RequestRefund(
    refundId: RefundId::fromString($ids->ulid()),
    charge: RefundedCharge::of($paymentId, $chargeTransactionId, $chargeReference),
    amount: Money::of('30.00', 'GBP'),
    reason: RefundReason::CustomerRequest,
    refundability: new ChargeRefundability(
        capturedAmount: Money::of('100.00', 'GBP'),
        alreadyRefundedTotal: Money::of('0.00', 'GBP'),
    ),
    route: RefundRoute::toGateway(),
));

$rejection = $result->match(
    err: fn (RefundRejection $rejection) => $rejection,                  // ->reason, ->message
    ok: fn (Refund $refund) => $refunds->persist($refund),   // null once persisted
);

// $rejection !== null: tell the caller; nothing was recorded
```

The aggregate shares its short name with the ledger transaction type
`Contracts\Ledger\TransactionTypes\Refund`. Where one file needs both, alias the transaction type:
`use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Refund as RefundTransaction;`.

`RefundedCharge` links the refund to what it undoes: the payment, the ledger `TransactionId` of the
charge, and the provider's charge reference (the same `ExternalRef` the capture carried). There is also
a constructor that takes an optional gateway credit note as a fourth argument.

`RefundReason` has six cases: `CustomerRequest`, `Duplicate`, `Fraudulent`, `OrderCancelled`,
`Goodwill` and `Other`.

### Refunding one line

For a single-item return out of a basket, name the order line as the seventh argument:

```php
use JoelButcher\Billing\Contracts\Ordering\LineId;

use function Superscript\Monads\Option\Some;

new RequestRefund($refundId, $charge, $amount, $reason, $refundability, RefundRoute::toGateway(), Some(LineId::fromString('line-2')));
```

One refund carries one amount, so a return of two items is two refunds.

## The cumulative cap, and what it does not guarantee

`ChargeRefundability` holds two numbers that **you supply**: how much the charge captured, and how much
has already been refunded against it. The refund is accepted only if it is positive, in the charge's
currency, and no more than what is left. Otherwise you get `Err(RefundRejection)` with the reason
`exceeds_refundable`.

Count every refund that has not failed in `alreadyRefundedTotal`, including ones still waiting for the
gateway. Money already promised back is not free to refund again.

This check runs at request time against the figures you pass. It is **not** a reservation. Two requests
racing against the same stale total will both be accepted, because each refund is its own stream and
cannot see the others. The core does not close that race, so you must:

- **serialise refund requests per charge**: read `alreadyRefundedTotal` inside the same lock or
  transaction that records the new refund, or send every refund for one charge through a single queue
  partition keyed on the charge.

The cap also does not know about time. Card schemes stop accepting refunds after their own window, and
only the gateway knows that window. A time-barred refund is submitted and comes back as a failure with
the provider's own error code. The usual answer is to refund the same amount onto stored balance
instead.

## The gateway route

```php
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Ports\Gateway\SupportsRefunds;
use JoelButcher\Billing\Core\Shared\Instants;

$gateway = $registry->forCapability(SupportsRefunds::class, $provider);
$result = $gateway->refund($chargeReference, Money::of('30.00', 'GBP'), RefundReason::CustomerRequest);

$result->match(
    err: fn (GatewayError $error) => $refund->fail($error, Instants::now($clock)),   // requested -> failed
    ok: $refund->submitToGateway(...),                                                // requested -> submitted_to_gateway
);
```

A `GatewayAck` means the provider took the instruction. It is not the money. When the provider's webhook
reports the outcome, name the provider's refund reference it carries:

```php
use JoelButcher\Ledger\Contracts\TransactionId;

$refund->succeedFromGateway($providerRef, TransactionId::fromString($ids->ulid()), $occurredAt);
// or
$refund->fail($gatewayError, $failedAt);                                  // submitted_to_gateway -> failed
```

The provider's messages can arrive out of order. If the call that submitted the refund timed out, no
acknowledgement was recorded, and the success webhook arrives with the refund still `requested`.
`succeedFromGateway()` then records the submission and the success together, under the reference the
webhook names. If an acknowledgement was recorded, the webhook must name the same reference, or it is
refused.

A message that repeats a fact already recorded changes nothing: an acknowledgement of the reference
the refund already holds, or a success reported again under that reference. A redelivered failure
still throws, because `failed` is terminal. Claim the provider's event id through your
`IdempotencyGuard` before acting, as described in
[Translating webhooks](../integration.md#translating-webhooks).

| From | Gateway route | Balance route |
|---|---|---|
| `requested` | `submitted_to_gateway`, `failed` | `succeeded` |
| `submitted_to_gateway` | `succeeded`, `failed` | (not reachable) |
| `succeeded` | `reversed` | terminal |
| `failed`, `reversed` | terminal | terminal |

A provider's success webhook settles a gateway refund from `requested` too: `succeedFromGateway()`
records `submitted_to_gateway` on the way, under the reference the webhook names, so the table's path
still holds.

### A refund the provider reverses

A provider can report a refund as succeeded and later as failed, for example when the card it went to
has been closed. The money is back with the merchant and still owed to the customer. Record it with
`reverse()`, not `fail()`: the refund did move money, so it is not a failure.

```php
$refund->reverse($gatewayError, TransactionId::fromString($ids->ulid()), $reversedAt);   // succeeded -> reversed
```

`reverse()` records `billing.refund.reversed` and is refused unless the refund is a gateway refund in
`succeeded`. A refund to the customer balance instructs no provider, so it is never reversed. Your
webhook translator decides which command a failure is from the refund's state: a failure of a pending
refund is `FailRefund`, a failure of a succeeded one is `ReverseRefund`.

## Recording what the provider reports

Each refund outcome a provider reports has a command under `JoelButcher\Billing\Core\Refunds\Command`,
so a provider's `GatewayEventTranslator` can return core commands rather than calling the aggregate
itself. Every command names its refund first, then takes the arguments of the aggregate method it
stands for, in the same order and under the same names. Your command handler retrieves the refund,
makes the call and persists it.

| Command | Arguments after `RefundId $refundId` | Handle with |
|---|---|---|
| `SubmitRefund` | `GatewayAck $ack` | `submitToGateway()` |
| `SucceedRefundFromGateway` | `ExternalRef $providerRef`, `TransactionId $transactionId`, `Instant $occurredAt` | `succeedFromGateway()` |
| `SucceedRefund` | `TransactionId $transactionId`, `Instant $occurredAt` | `succeed()` |
| `FailRefund` | `GatewayError $error`, `Instant $failedAt` | `fail()` |
| `ReverseRefund` | `GatewayError $error`, `TransactionId $transactionId`, `Instant $reversedAt` | `reverse()` |

The commands do not check the lifecycle. A step the refund's state does not allow is refused by the
aggregate when you handle it, as in the table under [The gateway route](#the-gateway-route).
A provider's success webhook returns `SucceedRefundFromGateway`. `SucceedRefund` is for a refund your own
code settles: on the balance route no provider reports anything, so your own code credits the balance
and then calls `succeed()`.

The commands carry no gateway event id either. A repeated acknowledgement or success under the
recorded reference changes nothing, but a redelivered failure is refused rather than ignored. Claim the provider's event id through
your `IdempotencyGuard` before returning any of them, as described in
[Translating webhooks](../integration.md#translating-webhooks).

## The balance route

```php
$result = Refund::request(new RequestRefund(
    $refundId,
    $charge,
    Money::of('12.00', 'GBP'),
    RefundReason::CustomerRequest,
    $refundability,
    RefundRoute::toCustomerBalance($customerBalanceId),
));
```

Nothing instructs a provider, so there is no ack and no decline. `submitToGateway()` and `fail()` are
both refused on this route.

**You settle it.** React to `billing.refund.requested` with the balance destination by crediting the balance the
route names, then mark the refund succeeded:

```php
use JoelButcher\Billing\Contracts\CustomerBalance\CreditOrigin;

$balance->credit(Money::of('12.00', 'GBP'), CreditOrigin::refundToBalance($refundId));
$balances->persist($balance);

$refund->succeed(TransactionId::fromString($ids->ulid()), $occurredAt);   // requested -> succeeded
$refunds->persist($refund);
```

`CreditOrigin::refundToBalance()` is the only way to record a `refund_to_balance` credit, and it has to
name a refund. Crediting the same refund a second time records nothing, so a redelivered
`billing.refund.requested` cannot credit the customer twice. The balance cannot check that the refund exists or covers the amount, so drive this
credit from the refund's own event rather than from arbitrary input. `RefundProcess` arms a window on
every refund, so a balance refund you forget to settle raises `RefundOutcomeOverdue`.

See the [Customer balance guide](customer-balance.md) for how stored credit is then spent.

## Posting to the ledger

Once a refund has succeeded, `producedTransaction()` returns the one transaction it contributes. Before
that it returns `None`.

```php
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\PostingPolicies;

$refund->producedTransaction()->inspect(function (Transaction $transaction) use ($ledger): void {
    $entry = PostingPolicies::default()->post($transaction, new DefaultChartOfAccounts());
    $ledger->recordTransaction($transaction, $entry)->expect('the period is open');
});
```

| Route | Transaction type | Default posting |
|---|---|---|
| Gateway | `refund` | Dr `refunds`, Cr `gateway_clearing:{provider}` |
| Customer balance | `refund_to_balance` | Dr `refunds`, Cr `customer_balance:internal` |

The transaction is linked to the original charge's reference and provenanced to the refund.
`RefundTransactionFactory::forSucceededRefund()` builds the same fact if you need it outside the
aggregate.

A reversed refund keeps its refund transaction, and `reversalTransaction()` returns a second one that
takes it back out: a `refund_reversal`, posted Dr `gateway_clearing:{provider}`, Cr `refunds`, with
the same amount, charge reference and provenance. It carries the tax the refund stated, so that tax is
owed again (Cr `tax_liability:{code}`). Post both. `RefundTransactionFactory::forReversedRefund()`
builds it outside the aggregate.

### Refunding a taxed supply

When the refund gives back part of a taxed sale, state the tax inside it. Pass three things on
`RequestRefund`:

- **`line`**: the order line the refund reverses.
- **`taxes`**: a `list<TaxTotal>`, one entry per code, inside the amount.
- **`position`**: the line's `CreditableLine`, the same position a credit note is built from.

```php
new RequestRefund(
    $refundId, $charge, Money::of('12.00', 'GBP'), RefundReason::CustomerRequest,
    $refundability, RefundRoute::toGateway(),
    line: Some($lineId),
    taxes: [new TaxTotal('VAT', Money::of('2.00', 'GBP'))],
    position: Some($creditableLine),
);
```

The tax is yours to work out, by the rules that applied to the original sale. `CreditableLine::taxFor()`
gives the share at the line's original rate if you want a starting figure. The refund's net is its amount
less its tax, and the refund must fit the position by the rules a credit note must. Otherwise `request()`
answers `Err` with `RefundRejectionReason::TaxExceedsRelievable`, and a message naming the rule. It refuses:

- tax stated with no position;
- a net that is not positive, or more than the line has left;
- a code the line never bore, or a code named twice;
- tax in another currency, below zero, or more than its bucket has left;
- a refund that clears the line's net but leaves tax in any bucket.

The tax is stored on `billing.refund.requested`. When the refund succeeds, on either route, its
transaction carries the tax, and the default posting relieves it:

```
Dr refunds                 10.00   the net
Dr tax_liability:VAT        2.00   the tax stated
  Cr gateway_clearing:acme 12.00   (customer_balance:internal on the balance route)
```

A refund that states no tax posts its gross whole against `refunds`, which is right for an untaxed sale.

The original order is the one record of what has been relieved against each of its lines, by credit
notes and refunds alike. Read the position from it, request the refund, then record the relief on the
original before you persist anything:

```php
use JoelButcher\Billing\Contracts\Ordering\RelievingDocument;

$original = $orders->retrieve($orderId);
$relievedBy = RelievingDocument::refund($refundId, $lineId);
$position = $original->creditPosition($lineId, $relievedBy);   // leaves out this refund's own relief

$refund = Refund::request(new RequestRefund(
    $refundId, $charge, Money::of('12.00', 'GBP'), RefundReason::CustomerRequest,
    $refundability, RefundRoute::toGateway(),
    line: Some($lineId),
    taxes: [new TaxTotal('VAT', Money::of('2.00', 'GBP'))],
    position: Some($position),
))->unwrap();                                           // or handle the RefundRejection

$original->recordLineCredit(
    $lineId,
    Money::of('10.00', 'GBP'),                          // the refund's net: its amount less its tax
    [new TaxTotal('VAT', Money::of('2.00', 'GBP'))],
    $relievedBy,                                        // the same relief again records nothing
);
$orders->persist($original);                            // first: a stale version fails here
$refunds->persist($refund);
```

The original refuses a relief the line cannot bear, counting every credit note and refund already
recorded against it, so two refunds, or a refund and a credit note, built from one stale read cannot
both relieve the same tax.

The relief is recorded when the refund is requested, not when it succeeds, so the original can refuse
it before any money moves. `billing.order.line_credited` therefore reserves the relief rather than
reporting it: the tax is relieved in the ledger only when the refund succeeds. A refund that then fails
at the gateway keeps its reservation: tax is never relieved twice, but a later credit for the same part
of the line is refused.

If persisting the refund fails after the original was persisted, retry the whole handler: the original
records the same relief only once.

## What happens to the order

`RefundProcess` follows refunds against each payment that funds an order:

1. On `billing.refund.requested` it starts watching the refund and arms a window (`gatewayWindow`).
2. On `billing.refund.failed` it stands the window down. No money left, so nothing is reversed.
3. On `billing.refund.succeeded` it asks for the amount this payment still has allocated to the order, and
   commands a `ReverseAllocation` for the refunded amount, capped at that figure. **Nothing is reversed
   in Allocation until the refund has actually succeeded.**
4. When Allocation confirms the reversal, it raises `RefundSettled` with the requested and reversed
   amounts.
5. If the window passes with no answer, it raises `RefundOutcomeOverdue`. It concludes nothing about
   the money, because only the gateway knows whether it left.
6. On `billing.refund.reversed`, once the refund's own reversal has settled, it offers what that reversal
   took out back to the order with a caused `AllocateFunding`, and raises `RefundReversalSettled` when
   Allocation has accounted for it. A reversal that arrives earlier waits for the refund to settle. If
   the order was paid another way in the meantime, Allocation records the surplus as an overpayment,
   which the notification reports as `excess`.

The reversal is a *caused* command. Your effect applier must apply it inside
`CausationContext::within()` so the resulting `billing.allocation.reversed` carries the `causation_id` the saga
is waiting for. Without that, the saga never recognises the reversal and stalls. See
[Process managers](process-managers.md).

Moving the order into a refunded state is your handler's job. When `RefundSettled` arrives, update your
running refunded total and call `markPartiallyRefunded(Money)` or `markRefunded(Money)` on the order with
the cumulative amount. Each further partial refund calls `markPartiallyRefunded()` again with the new
total. A paid or completed order can be refunded. A refund of an order that is only partially paid takes
its funding back instead, so recompute its paid state. See [Ordering](ordering.md#refunded-state) for the
exact rules.

When `RefundReversalSettled` arrives, the refund is no longer a refund. Take its `refunded` amount,
what the refund was for, out of your running refunded total and out of the already-refunded total you
supply to `ChargeRefundability`, then run your paid-state handler: the order follows its restored allocation from
`refunded` or `partially_refunded` back to `paid`, or from `refunded` to `partially_paid` if only part
came back. How to pay the customer what they are still owed is yours to decide.

## Events

| Event | Recorded when |
|---|---|
| `billing.refund.requested` | A refund passed the cap and was opened |
| `billing.refund.submitted_to_gateway` | The provider acknowledged the instruction |
| `billing.refund.succeeded` | The money went back (or onto stored balance) |
| `billing.refund.failed` | The provider declined it |
| `billing.refund.reversed` | The provider failed it after it succeeded; the money is back |

See [Event names](../reference/event-names.md) for the full catalogue.

## What it refuses

| Refusal | How it surfaces | Why |
|---|---|---|
| An amount that is zero, negative, in another currency, or over what is left | `Err(RefundRejection)` with reason `exceeds_refundable` | The cumulative cap |
| A `ChargeRefundability` whose already-refunded total exceeds the capture, is negative, or is in another currency | `InvalidArgumentException` on construction | The figures you supplied cannot describe a real charge |
| `submitToGateway()` or `fail()` on a balance refund | `DomainException` | No provider was instructed |
| `succeed()` on a gateway refund still in `requested` | `DomainException` | The provider has to take the instruction first; a webhook uses `succeedFromGateway()` |
| `succeedFromGateway()` naming a different reference from the one recorded | `DomainException` | The report is about another refund at the provider |
| `succeedFromGateway()` on a balance refund | `DomainException` | No provider was instructed |
| `reverse()` on a refund that has not succeeded, or on a balance refund | `DomainException` | Only money that went back through a provider can come back |
| Any other step after `succeeded`, `failed` or `reversed` | `DomainException` | A repeat of a recorded acknowledgement or success changes nothing, even after a reversal; a repeated reversal or failure is refused, so claim the provider's event id first |

Assert the `DomainException` cases with `AggregateScenario::thenFailsWith()`. See [Testing](../testing.md).

## Next

- [`examples/07-refund.php`](../../examples/07-refund.php): a refund from request to ledger entry and
  allocation reversal.
- [Payments](payments.md) and [Allocation](allocation.md).
