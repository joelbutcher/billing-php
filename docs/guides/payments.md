# Payments

A **payment** is one attempt to collect money through one provider. It has a lifecycle (initiated,
authorized, captured, failed, disputed and so on), and it can fail. A **transaction** is the fact the
ledger records once money has actually moved. The Payments context owns the first and produces the
second.

Three rules shape everything on this page:

- **A decline is a value, not an exception.** Gateways return `Result<GatewayAck, GatewayError>`, and a
  payment records a failure as state you can read back with `failure()`.
- **A retry is a new payment.** A failed attempt stays failed. Collecting again means initiating a fresh
  `Payment` with its own `PaymentId`.
- **One payment, one provider.** Every reference, error and acknowledgement fed into a payment must
  belong to the provider it was initiated against. Mixing providers is refused with a
  `DomainException`.

This page uses a fictional provider called `acme`. Every rule on this page also has a
worked scenario in [`features/payments.feature`](../../features/payments.feature) (plain-English scenarios, written in Gherkin and run by the test suite with Behat).

## Method families

Every payment is initiated with a `MethodFamily`, and the family decides which lifecycle it follows.

| Family | Wire value | Use it for | Gateway capability |
|---|---|---|---|
| `Instant` | `instant` | A one-shot card or wallet charge, captured straight away | `SupportsInstantCharge` |
| `AuthCapture` | `auth_capture` | Hold funds now, capture some or all later | `SupportsAuthorizeCapture`, plus optionally `SupportsIncrementalAuthorization` and `SupportsAuthorizationReversal` |
| `Mandate` | `mandate` | Direct debit: submitted now, confirmed by the scheme days later | `SupportsMandates` |
| `Recurring` | `recurring` | A merchant-initiated charge against a stored card (renewals, instalments) | `SupportsRecurring` |

There is no family for a financed purchase. A lender pays for a financed order through a
[lender advance](financing.md), never through a payment.

## Opening a payment

```php
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Payments\PaymentMethodToken;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Payments\Command\InitiatePayment;
use JoelButcher\Billing\Infra\Payments\Payment;

use function Superscript\Monads\Option\Some;

$acme = Provider::fromString('acme');
$card = new PaymentMethodToken(new ExternalRef($acme, 'payment_method', 'pm_123'));

$payment = Payment::initiate(new InitiatePayment(
    paymentId: PaymentId::fromString($ids->ulid()),
    family: MethodFamily::Instant,
    amount: Money::of('42.00', 'GBP'),
    provider: $acme,
    orderId: Some($orderId),        // None() for a standalone payment, such as a balance top-up
    paymentMethod: Some($card),
));

$payments->persist($payment);
```

`InitiatePayment` takes an optional seventh argument, `storedCredential`, covered under
[Recurring charges](#recurring-charges).

The core never sees card numbers. `PaymentMethodToken` wraps the gateway's own token as an
`ExternalRef`, and every other reference in this context is opaque in the same way.

## How the outcome arrives

A gateway call returns a `GatewayAck` when the provider *accepted the instruction*. That is not money.
The money arrives later, by webhook, which your `GatewayEventTranslator` turns into a command such as
`capture()`. The flow for every family is the same shape:

1. Call the gateway capability (charge, authorize, collect).
2. On `Err(GatewayError)`, record the decline with `fail()`. On `Ok(GatewayAck)`, keep the ack's
   reference in your own read model so you can match the webhook later. Only call a payment method on
   the ack where the family needs one (`authorize()`, `submit()`).
3. When the provider's webhook lands, call the method that records the outcome, passing the provider's
   event id.

Do not call `requireAction()` just because the gateway acked. It moves the payment to
`requires_action`, which means the payer has to do something (a 3-D Secure challenge, a redirect,
mandate setup). Call it only when the provider tells you that.

### Webhook redelivery

Providers deliver webhooks at least once. The methods fed by webhooks take a `$gatewayEventId` and
record nothing when they see an id they have already processed:

- `capture()`, `confirm()`, `fail()`, `dispute()`, `resolveDispute()`, `chargeDisputeFee()`

The others (`requireAction()`, `authorize()`, `submit()`, `void()`) do not take an event id. Called a
second time they are refused by the lifecycle with a `DomainException`, so your translator should claim
the provider event id through an `IdempotencyGuard` before it acts. See
[Translating webhooks](../integration.md#translating-webhooks) and [`examples/06-webhook-translation.php`](../../examples/06-webhook-translation.php).

Pass the provider's real event id through. Do not mint one: the aggregate's de-duplication only works if
a redelivery carries the same id as the original.

## Instant charges

```php
use JoelButcher\Billing\Contracts\Ports\Gateway\ChargeRequest;
use JoelButcher\Billing\Contracts\Ports\Gateway\SupportsInstantCharge;
use JoelButcher\Billing\Contracts\Shared\IdempotencyKey;

use function Superscript\Monads\Option\None;
use function Superscript\Monads\Option\Some;

$gateway = $registry->forCapability(SupportsInstantCharge::class, $acme);

$result = $gateway->charge(new ChargeRequest(
    amount: $payment->amount(),
    paymentMethod: $card->ref,
    customer: None(),
    description: Some('Order ' . $orderId->toString()),
    idempotencyKey: IdempotencyKey::fromString('charge:' . $payment->aggregateRootId()->toString()),
));

if ($result->isErr()) {
    // A synchronous decline has no webhook event, so derive a stable id from the request.
    $payment->fail($result->unwrapErr(), 'charge:' . $payment->aggregateRootId()->toString());
}

$payments->persist($payment);
```

Later, the provider's "charge succeeded" webhook becomes:

```php
$payment->capture(
    Money::of('42.00', 'GBP'),
    new ExternalRef($acme, 'charge', 'ch_789'),   // the provider's charge reference
    'evt_001',                                     // the provider's event id
    $occurredAt,                                   // when the provider says it happened
);
```

An instant payment captures once, up to its face amount. A second capture, or one above the amount, is
refused.

If the provider asks for a 3-D Secure challenge first, record `requireAction(ExternalRef)` with the
provider's action reference. The payment moves to `requires_action` and can still be captured or
failed from there.

| From | Allowed next states |
|---|---|
| `initiated` | `requires_action`, `captured`, `failed` |
| `requires_action` | `captured`, `failed` |
| `captured` | `disputed` |
| `disputed` | back to `captured` (won) or `dispute_lost` (lost), via `resolveDispute()` |

`failed` and `dispute_lost` are terminal.

## Authorize now, capture later

An authorization places a hold. You capture against it later, once or several times depending on the
card programme.

```php
use JoelButcher\Billing\Contracts\Payments\AuthorizationTerms;
use JoelButcher\Billing\Contracts\Ports\Gateway\AuthorizeRequest;
use JoelButcher\Billing\Contracts\Ports\Gateway\SupportsAuthorizeCapture;

$gateway = $registry->forCapability(SupportsAuthorizeCapture::class, $acme);
$amount = Money::of('100.00', 'GBP');

$result = $gateway->authorize(new AuthorizeRequest(
    amount: $amount,
    paymentMethod: $card->ref,
    customer: None(),
    captureBy: None(),
    description: None(),
    idempotencyKey: IdempotencyKey::fromString('auth:' . $payment->aggregateRootId()->toString()),
));

if ($result->isOk()) {
    $payment->authorize($amount, AuthorizationTerms::singleCapture($amount), $result->unwrap()->ref);
}
```

### Authorization terms

`AuthorizationTerms` says what the card programme allows with this hold. There is no default on
purpose: programmes differ, and assuming either answer would be wrong for many of them. Your adapter
knows the acquirer and programme, so it supplies the terms.

| Constructor | Hold after a partial capture | Overcapture |
|---|---|---|
| `AuthorizationTerms::singleCapture($amount)` | Released. A further capture needs a new authorization | none |
| `AuthorizationTerms::survivingPartialCapture($amount)` | Still drawable, so you can capture again | none |
| `new AuthorizationTerms(bool $holdSurvivesPartialCapture, Money $overcaptureAllowance)` | as given | Captures may total up to the authorized amount plus the allowance (tips, fuel) |

With `singleCapture`, capturing £60 of a £100 hold leaves nothing to draw on. A second capture is
refused with a message saying the hold was released, rather than one about the ceiling, so you know you
need a new authorization.

### Working with the hold

| Method | What it does | Moves state? |
|---|---|---|
| `requestCapture(Money)` | Records that you asked the gateway to capture. Allowed from `authorized`, or from `captured` while the hold is still drawable | No |
| `capture(Money, ExternalRef, $gatewayEventId, Instant)` | The gateway confirmed a capture. Bounded by the capture ceiling | Yes, to `captured` |
| `incrementAuthorization(Money, ExternalRef)` | Raises a live hold by the amount given (hotels, car hire). Additive: name what to add, never the new total | No |
| `reverseAuthorization(Money, ExternalRef)` | Hands back part of the undrawn hold without ending the payment | No |
| `void(ExternalRef)` | Releases the whole hold before any capture. Terminal | Yes, to `voided` |
| `expireAuthorization(Instant)` | The hold lapsed unused. Terminal | Yes, to `authorization_expired` |

Increments and reversals need a hold that still exists: `authorized`, or `captured` when the terms say
the hold survives a partial capture. The gateway side of these is `SupportsIncrementalAuthorization` and
`SupportsAuthorizationReversal`. A provider that cannot do them simply does not implement those
interfaces.

| From | Allowed next states |
|---|---|
| `initiated` | `requires_action`, `authorized`, `failed` |
| `requires_action` | `authorized`, `failed` |
| `authorized` | `captured`, `voided`, `authorization_expired` |
| `captured` | `captured` (a further capture, if the hold survives), `disputed` |
| `disputed` | back to `captured` (won) or `dispute_lost` (lost) |

`AuthCaptureProcess` follows auth/capture payments that fund an order. It arms an authorization window
when the hold is placed, allocates each capture to the order, commands `ExpireAuthorization` if the
window passes with nothing captured, and commands `VoidAuthorization` if the order is cancelled before
any capture. See [Process managers](process-managers.md).

## Direct debit (mandate)

A direct debit is submitted to the scheme and confirmed days later. It can also fail late, after it was
confirmed, when the payer's bank raises an indemnity claim.

```php
use JoelButcher\Billing\Contracts\Payments\MandateReference;
use JoelButcher\Billing\Contracts\Ports\Gateway\CollectionRequest;
use JoelButcher\Billing\Contracts\Ports\Gateway\SupportsMandates;

$mandate = new ExternalRef($acme, 'mandate', 'md_123');
$gateway = $registry->forCapability(SupportsMandates::class, $acme);

$result = $gateway->collect(new CollectionRequest(
    amount: Money::of('9.99', 'GBP'),
    mandate: $mandate,
    chargeDate: None(),
    description: None(),
    idempotencyKey: IdempotencyKey::fromString('collect:' . $payment->aggregateRootId()->toString()),
));

if ($result->isOk()) {
    $payment->submit($result->unwrap()->ref);   // initiated -> submitted
}

// Keep the mandate token on the payment, if you want it there.
$payment->attachMandateReference(new MandateReference($mandate));
```

When the scheme confirms, call `confirm(Money, ExternalRef, $gatewayEventId, Instant)`. That is the
direct-debit equivalent of a capture: it is what produces a charge for the ledger. If the scheme
rejects the collection before confirming, call `fail()`.

| From | Allowed next states |
|---|---|
| `initiated` | `requires_action`, `submitted`, `failed` |
| `requires_action` | `submitted`, `failed` |
| `submitted` | `confirmed`, `failed` |
| `confirmed` | `disputed` (a late failure or indemnity claim) |
| `disputed` | back to `confirmed` (won) or `dispute_lost` (lost) |

Mandate references live on the payment. `attachMandateReference()` is refused if one is already held or
the payment has ended; `revokeMandate()` removes it. There is no customer-level mandate in this
release, so if you reuse a mandate across collections, keep it in your own records and attach it to
each payment.

`DirectDebitCollectionProcess` arms a confirmation window on `billing.payment.submitted`, allocates the
confirmed amount to the order, and raises `DirectDebitConfirmationOverdue` if the window passes. It
stays open after that, so a late confirmation still lands. If the order was cancelled or expired in the
meantime, its allocation is closed and the confirmed money is recorded as an overpayment for you to
refund or credit. In tests, `FakeMandateGateway` builds the
scheme's webhooks for you with `schemeConfirmation()` and `schemeFailure()`.

## Recurring charges

Card schemes require a merchant-initiated charge to say so, and to name the transaction in which the
cardholder agreed to store their card. Without that, the charge is declined or loses its liability
shift. `StoredCredential` carries both.

**The first, customer-present payment** stores the credential. Initiate it as an `Instant` payment with
`StoredCredential::initial()`, and record the network transaction id when the provider tells you it:

```php
use JoelButcher\Billing\Contracts\Payments\StoredCredential;

$first = Payment::initiate(new InitiatePayment(
    PaymentId::fromString($ids->ulid()),
    MethodFamily::Instant,
    Money::of('12.00', 'GBP'),
    $acme,
    Some($orderId),
    Some($card),
    Some(StoredCredential::initial()),
));

// later, from the provider's response or webhook:
$first->recordNetworkTransaction(new ExternalRef($acme, 'network_transaction', 'ntid_1'));
```

`recordNetworkTransaction()` can be called once, only for card families, and not after the payment has
ended (failed, voided, expired or dispute lost).

**Each renewal** is a `Recurring` payment that references it:

```php
use JoelButcher\Billing\Contracts\Ports\Gateway\RecurringChargeRequest;
use JoelButcher\Billing\Contracts\Ports\Gateway\SupportsRecurring;

$networkTransaction = new ExternalRef($acme, 'network_transaction', 'ntid_1');
$credential = StoredCredential::merchantInitiated($networkTransaction);

$renewal = Payment::initiate(new InitiatePayment(
    PaymentId::fromString($ids->ulid()),
    MethodFamily::Recurring,
    Money::of('12.00', 'GBP'),
    $acme,
    Some($renewalOrderId),
    Some($card),
    Some($credential),
));

$result = $registry->forCapability(SupportsRecurring::class, $acme)->chargeStoredCredential(
    new RecurringChargeRequest(
        new ChargeRequest(
            $renewal->amount(),
            $card->ref,
            None(),
            None(),
            IdempotencyKey::fromString('charge:' . $renewal->aggregateRootId()->toString()),
        ),
        $credential,
    ),
);
```

A recurring payment follows the instant lifecycle. Opening one without a stored credential is refused,
and so is a stored credential on a `Mandate` payment. `StoredCredential::customerInitiated()`
covers a later checkout where the cardholder is present and pays with a stored card.

## Disputes and chargebacks

A dispute can be raised against a `captured` or `confirmed` payment:

```php
$payment->dispute(Money::of('42.00', 'GBP'), new ExternalRef($acme, 'dispute', 'dp_1'), 'evt_010', $occurredAt);
```

The amount may be less than the settled total but not more. While a dispute is open, a second one is
refused.

When the scheme decides, record the outcome. It is required, and it applies to the whole case:

```php
use JoelButcher\Billing\Contracts\Payments\DisputeOutcome;

$payment->resolveDispute(DisputeOutcome::Won, 'evt_011');   // back to captured / confirmed
$payment->resolveDispute(DisputeOutcome::Lost, 'evt_011');  // dispute_lost, terminal
```

A dispute that is lost or never contested should still be resolved as `Lost`, so it is distinguishable
from one still being fought. An issuer that escalates after you win simply raises a new dispute.

The scheme's dispute fee is separate. Record it with `chargeDisputeFee(Money, ExternalRef,
$gatewayEventId, Instant)`. It moves no state, can arrive after the dispute has ended, and may land
more than once for an escalated case. It is refused only if the payment was never disputed.

`ChargebackProcess` reverses the payment's allocation when a dispute is raised, arms an evidence
window (raising `ChargebackEvidenceDue`), and puts the money back on the order if the dispute is won.
See [Process managers](process-managers.md).

## Posting to the ledger

`PaymentTransactionFactory` turns a recorded payment event into the ledger `Transaction` it represents.
You call it from the handler that reacts to the event.

| Event | Factory | Transaction type | Default posting |
|---|---|---|---|
| `billing.payment.captured` | `fromCaptured()` | `charge` | Dr `gateway_clearing:{provider}`, Cr `accounts_receivable` |
| `billing.payment.confirmed` | `fromConfirmed()` | `charge` | as above |
| `billing.payment.disputed` | `fromDisputed()` | `chargeback` | Dr `chargebacks`, Cr `gateway_clearing:{provider}` |
| `billing.payment.dispute_fee_charged` | `fromDisputeFeeCharged()` | `dispute_fee` | Dr `dispute_fees:{provider}`, Cr `gateway_clearing:{provider}` |

```php
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\PostingPolicies;
use JoelButcher\Billing\Core\Payments\PaymentTransactionFactory;
use JoelButcher\Ledger\Contracts\TransactionId;

// $event is the PaymentCaptured payload, $paymentId the stream it was recorded on.
$transaction = PaymentTransactionFactory::fromCaptured($event, TransactionId::fromString($ids->ulid()), $paymentId);
$entry = PostingPolicies::default()->post($transaction, new DefaultChartOfAccounts());

// Result<JournalSource, ClosedAccountingPeriod>: in production, handle the Err
$ledger->recordTransaction($transaction, $entry)->expect('the period is open');
```

Each transaction keeps the provider's reference as its `externalRef`, which is what settlement
reconciliation later matches a payout line against. It is provenanced to the payment, so a ledger line
always traces back to the attempt that produced it.

No factory builds the ledger fact for a dispute you **won**, because `billing.payment.dispute_resolved` carries
no amount. Build a `Transaction` with the `ChargebackReversal` type yourself, for the amount the scheme
returned. See the [Ledger guide](ledger.md) and [transaction types](../reference/transaction-types.md).

## Events

| Event | Recorded when |
|---|---|
| `billing.payment.initiated` | The attempt is opened |
| `billing.payment.action_required` | The provider needs the payer to act |
| `billing.payment.authorized` | A hold is placed |
| `billing.payment.authorization_incremented` | A live hold is raised |
| `billing.payment.authorization_reversed` | Part of the undrawn hold is handed back |
| `billing.payment.capture_requested` | You asked the gateway to capture |
| `billing.payment.captured` | The gateway confirmed a capture |
| `billing.payment.submitted` | A direct debit went to the scheme |
| `billing.payment.confirmed` | The scheme confirmed a direct debit |
| `billing.payment.failed` | A decline or failure |
| `billing.payment.voided` | A hold was released |
| `billing.payment.authorization_expired` | A hold lapsed unused |
| `billing.payment.disputed` | A dispute or indemnity claim was raised |
| `billing.payment.dispute_resolved` | The scheme decided the dispute |
| `billing.payment.dispute_fee_charged` | The scheme charged a dispute fee |
| `billing.payment.network_transaction_recorded` | The scheme issued a network transaction id |
| `billing.payment.mandate_reference_attached` | A mandate token was attached |
| `billing.payment.mandate_revoked` | The mandate token was removed |

These names are permanent storage identifiers. The full catalogue is in
[Event names](../reference/event-names.md).

## What it refuses

Every refusal is a `DomainException` thrown before
anything is recorded. In tests, assert them with `AggregateScenario::thenFailsWith()` and pass a message
substring, because most of these share the exception class. See [Testing](../testing.md).

| Refusal | Why |
|---|---|
| A transition the family's table does not allow, for example capturing a failed payment ("Cannot capture a payment in the failed state.") | The lifecycle is per family, and terminal states accept nothing |
| A reference, error or token from another provider | A payment stream never mixes providers |
| An amount in a different currency from the payment | Money in one attempt is in one currency |
| Captures totalling more than the ceiling (face amount, or authorized amount plus overcapture allowance) | You cannot collect more than was agreed |
| A second capture after a single-capture hold was released | The programme released the residual hold; authorize again |
| Incrementing or reversing a hold that is no longer drawable | There is no live hold to change |
| Reversing more than the undrawn part of the hold | Money already captured is refunded, not reversed |
| A dispute above the settled amount, or while one is open | One open case at a time, bounded by what settled |
| Resolving a payment that is not disputed | Only an open dispute has an outcome to record |
| A dispute fee on a payment never disputed | The fee is charged for a dispute |
| A recurring payment with no stored credential, or a credential on a mandate payment | The scheme needs the credential; direct debits use a mandate instead |
| A second network transaction id, or one on an ended payment | It is issued once and later charges chain to it |

## Next

- [Refunds](refunds.md): sending money back against a captured charge.
- [Allocation](allocation.md): how a captured payment pays an order.
- [Process managers](process-managers.md): the sagas that follow payments for you.
- [`examples/02-pay-an-order.php`](../../examples/02-pay-an-order.php) and
  [`examples/03-expected-failures.php`](../../examples/03-expected-failures.php).
