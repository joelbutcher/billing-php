# Customer balance

A customer balance is stored credit the customer can spend: an overpayment you kept, a refund paid onto
account, a goodwill gesture, a prepayment. It also keeps a mirror of any balance a payment provider
holds for the customer, so you can tell when the two drift apart.

The aggregate is `Infra\CustomerBalance\CustomerBalance`, and the interface is
`Contracts\CustomerBalance\CustomerBalanceAggregateRoot`. Every rule on this
page also has a worked scenario in [`features/customer_balance.feature`](../../features/customer_balance.feature) (plain-English scenarios, written in Gherkin and run by the test suite with Behat).

- [Opening a balance](#opening-a-balance)
- [Crediting](#crediting)
- [Spending credit on an order](#spending-credit-on-an-order)
- [Debiting and reversing](#debiting-and-reversing)
- [Currencies](#currencies)
- [Refunds onto the balance](#refunds-onto-the-balance)
- [A balance held by the provider](#a-balance-held-by-the-provider)
- [Balance-first collection](#balance-first-collection)
- [A top-up charged back](#a-top-up-charged-back)
- [Settling what is owed from new credit](#settling-what-is-owed-from-new-credit)
- [The ledger side](#the-ledger-side)
- [Events](#events)
- [What it refuses](#what-it-refuses)

---

## Opening a balance

```php
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Infra\CustomerBalance\CustomerBalance;

$balance = CustomerBalance::open(CustomerBalanceId::fromString('cbal-cus-1'));
```

`open()` records nothing on its own; the stream starts with the first credit. Most applications keep one
balance per customer and store the mapping from customer to balance id in their own read model.

## Crediting

`credit(Money $amount, CreditOrigin $origin)` adds credit. Every credit says why it exists:

```php
use JoelButcher\Billing\Contracts\CustomerBalance\CreditOrigin;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditSource;

$balance->credit(Money::of('20.00', 'GBP'), CreditOrigin::of(CreditSource::Goodwill));

$balance->internalAvailableIn(Currency::of('GBP'));   // £20.00
```

| `CreditSource` | Wire value | Use it for | Ledger type it posts as |
|---|---|---|---|
| `Overpayment` | `overpayment` | An allocation overpayment you are keeping as credit. | `balance_credit` |
| `Prepayment` | `prepayment` | Money paid in advance of any order. | `balance_credit` |
| `Goodwill` | `goodwill` | A gesture the business pays for. | `goodwill_credit` |
| `CreditNote` | `credit_note` | Credit raised by a corrective document (`billing.order.netted_to_credit`). | `credit_note` |
| `RefundToBalance` | `refund_to_balance` | A refund paid onto account instead of back to the card. | `refund_to_balance` |

The source matters because it decides **who paid for the credit**, and so which account the ledger
debits. The credit is a liability to the customer whichever way it arose. See
[the ledger side](#the-ledger-side).

`CreditOrigin::of()` takes any source except `RefundToBalance`, which must name the refund it settles:
see [refunds onto the balance](#refunds-onto-the-balance).

Credit a top-up with `CreditOrigin::prepaymentFor($paymentId, $charge, $captureEventId)`, naming the
payment the money came in on, the gateway charge that captured it, and the gateway event that reported
the capture. It is an ordinary prepayment that also says where it
came from. The payment is what lets a chargeback on it be recovered from this balance: see
[a top-up charged back](#a-top-up-charged-back). The charge is what lets the customer
[withdraw](#paying-credit-back-to-the-customer) the money later; a top-up that names no charge can be
spent but never paid back. The capture event is what makes the credit safe to redeliver: the balance
credits each capture once, so the same `billing.payment.captured` arriving again records nothing. A different
capture on the same payment is credited as usual. A prepayment that names no capture is credited every
time it arrives.

```php
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;

// In your handler for the top-up's billing.payment.captured, with the payment's correlation_id carried onto the command:
$balance->credit(
    Money::of('20.00', 'GBP'),
    CreditOrigin::prepaymentFor(
        PaymentId::fromString('pay-top-up-1'),
        new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1'),   // the provider's reference for the capture
        $captured->gatewayEventId,                                           // the same capture again records nothing
    ),
);
```

## Spending credit on an order

`applyToOrder(OrderId $orderId, Money $amount)` spends credit against an order. It returns a `Result`,
because "not enough credit" is a normal outcome, not a bug:

```php
use JoelButcher\Billing\Contracts\CustomerBalance\BalanceRejection;

$balance->applyToOrder(OrderId::fromString('order-1'), Money::of('30.00', 'GBP'))->match(
    err: fn (BalanceRejection $rejection) => $rejection->reason,   // BalanceRejectionReason::InsufficientBalance
    ok: fn (Money $applied) => $applied,                           // £30.00, and billing.balance.applied_to_order is recorded
);
```

It **refuses rather than caps**. Applying £30 from a £20 balance does not apply £20; it returns
`Err(BalanceRejection)` and records nothing. Capping would move a different amount of money than you
asked for, and anything built on the request (a saga splitting a bill across sources, say) would then
under-collect without knowing it. If you want "use whatever credit there is", read
`internalAvailableIn()` first and ask for `Money::min()` of that and the amount owed.

Name the application if it can arrive more than once. The third argument, `$application`, is an
identity the balance applies only once: pass the `EffectKey` value for a draw the settlement saga
commanded, or the id of your own message that asked for it. The same identity again records nothing and
answers `Ok` with the amount first applied, even if the balance has since been spent or this call asked
for a different amount. The same identity for a different order throws, because a redelivery always
names the same order. A rejection records nothing, so the identity stays free to try again. Without
an identity every call applies, and one order can take several applications, each under its own name:

```php
$balance->applyToOrder($orderId, Money::of('30.00', 'GBP'), 'usage-evt-1');   // applies £30
$balance->applyToOrder($orderId, Money::of('30.00', 'GBP'), 'usage-evt-1');   // Ok(£30), records nothing
```

Applying credit to an order does not, by itself, make the order paid. The application is a funding
source. It reaches the order through Allocation, as `FundingSourceRef::balanceApplication(...)`, and the
order's paid state follows from the allocation total (see [allocation](allocation.md)).

## Debiting and reversing

| Method | What it does |
|---|---|
| `debit(Money $amount)` | Takes credit off the balance for a reason other than an order, such as expiring it under your own policy. Throws if the balance does not cover it. To pay credit back to the customer, use a withdrawal instead (below). |
| `debitFor(ExternalRef $charge, Money $amount)` | Settles a charge your own billing system raised, when the core holds no order for it. Returns `Result<Money, BalanceRejection>`: an insufficient balance is an `Err`, never capped. Debiting a charge already debited for the same amount takes nothing and answers `Ok` again; the same charge with a different amount throws. |
| `reverseApplication(OrderId $orderId, Money $amount)` | Puts back credit previously applied to an order, for example when that order is refunded or cancelled. Bounded by what was applied to that order in that currency. |

Note the difference with `applyToOrder()` and `debitFor()`: `debit()` and `reverseApplication()` throw a
`DomainException` when they cannot be honoured. They are instructions from your own code, which can
check the balance first, so asking for more than is there is a bug rather than an expected outcome.

## Paying credit back to the customer

A withdrawal pays unused credit back to the card that topped it up. It is an instruction to the gateway
with an outcome that arrives later, so it runs through four calls on the balance:

| Method | What it does |
|---|---|
| `requestWithdrawal(WithdrawalId, Money, ExternalRef $topUpCharge, ChargeRefundability)` | Reserves the money so it cannot be spent while the refund is in flight. Returns `Result<Money, BalanceRejection>`: `charge_not_a_top_up` when the charge did not top this balance up in that currency, `owed_outstanding` while `owedIn()` is above zero (a chargeback the balance could not cover, or an open claim), `insufficient_balance` when the balance does not cover it, `exceeds_top_up` when it is more card cash than the top-up left on the balance, and `exceeds_refundable` when the top-up charge cannot refund that much, counting this balance's earlier withdrawals on it. None is capped. The same id and request again answers `Ok` and reserves nothing more, or `withdrawal_already_failed` once it has failed; the same id for a different request throws. |
| `submitWithdrawal(WithdrawalId, GatewayAck)` | Records that the gateway accepted the refund. Refuses an acknowledgement from a provider other than the top-up charge's. |
| `markWithdrawalPaid(WithdrawalId, Instant)` | Records that the gateway confirmed the refund. Only a submitted withdrawal can be paid. |
| `failWithdrawal(WithdrawalId, GatewayError, Instant)` | Records that the gateway declined, straight away or later. The reserved money is spendable again. Call it only for a confirmed decline: a timeout may still refund the card, so keep the reservation until you know. |

`withdrawalState()` tells you where a withdrawal has got to, and `producedWithdrawalTransaction()`
returns the `balance_payout` to post once it is paid. Paid and failed are final: a confirmation that
arrives after a recorded failure throws, because the money has then gone back twice and needs a person.

Build `ChargeRefundability` for the top-up charge from its refunds. The balance adds its own open and
paid withdrawals against the same charge, so two withdrawals cannot together exceed what the card paid
in; leave them out of the already-refunded total. When you refund the charge through `Refund` instead,
count those withdrawals in. Each withdrawal names one top-up charge.

Only card cash comes back out. The balance keeps two records for this:

- **What each top-up funded.** Every credit made with `prepaymentFor($payment, $charge)` adds to its
  charge's total in that currency. A withdrawal must name one of those charges, and can take no more
  than its total, less what a chargeback on its payment claimed and less this balance's open and paid
  withdrawals against it. A won dispute gives the claim back.
- **How much card cash is still on the balance.** Spending (`applyToOrder()`, `debit()`, `debitFor()`)
  draws on goodwill, refund credits, credit notes and overpayments first, and on card cash only once
  they run out. A withdrawal or a top-up's own chargeback takes cash first. Reversing an order's
  application gives back the cash it drew, and no more; a declined withdrawal gives back what it
  reserved.

So a customer who tops up £100, spends £80 and is then given £80 of goodwill holds £100, but can
withdraw only £20: the goodwill is theirs to spend, not to take to the card.

Requesting a withdrawal again under an id that already failed answers `withdrawal_already_failed` and
reserves nothing: the failure released the money, so a retry needs a new withdrawal id.

No saga reverses a balance application for you. If a refund or chargeback should give the customer
their credit back, your handler calls `reverseApplication()`.

## Currencies

Balances are kept per currency. A GBP credit and a EUR credit sit side by side, and neither can be
spent in the other currency. There is no conversion.

```php
$balance->credit(Money::of('20.00', 'GBP'), CreditOrigin::of(CreditSource::Goodwill));
$balance->credit(Money::of('15.00', 'EUR'), CreditOrigin::of(CreditSource::Overpayment));

$balance->internalAvailableIn(Currency::of('GBP'));   // £20.00
$balance->internalAvailableIn(Currency::of('EUR'));   // €15.00
```

Stored credit does not expire. If your terms say it should, schedule that yourself and `debit()` it.

## Refunds onto the balance

A refund can go back to the card or onto the customer's balance (see [refunds](refunds.md)). A credit for
a refund must name the refund:

```php
use JoelButcher\Billing\Contracts\Refunds\RefundId;

$balance->credit(Money::of('12.00', 'GBP'), CreditOrigin::refundToBalance(RefundId::fromString('ref-1')));
```

`CreditOrigin::of(CreditSource::RefundToBalance)` throws `InvalidArgumentException`. The cumulative
refund cap lives on the refund, so a refund credit that named no refund would be money handed back that
passed no cap.

Crediting the same refund twice is a no-op. Messages are delivered at least once, so a redelivered
`billing.refund.requested` must not hand the customer a second copy. Other sources are never deduplicated: two
goodwill credits of the same amount are two credits.

On the balance route nothing in the core issues this credit for you yet. Your handler reacts to
`billing.refund.requested` with a customer-balance destination, credits the balance as above, and then calls
`succeed()` on the refund. `RefundProcess` watches for that `succeed()` and raises `RefundOutcomeOverdue`
if it never comes.

## A balance held by the provider

Some providers keep their own customer balance and apply it to invoices automatically. The aggregate
keeps a **mirror** of that balance, separate from the internal one:

| Method | Use it when |
|---|---|
| `pushGatewayCredit(Money $amount, CreditOrigin $origin, ExternalRef $customer)` | You credited the provider's balance (through `SupportsCustomerBalance::credit()`). Raises the mirror. A push naming a refund or top-up capture already pushed records nothing. |
| `ingestGatewayApplication(Money $amount, ExternalRef $invoice, string $gatewayEventId)` | A webhook says the provider applied some of its balance to an invoice. Lowers the mirror. |
| `reconcileMirror(Money $gatewayBalance)` | You fetched the provider's balance (through `SupportsCustomerBalance::fetch()`) and want to compare. |

```php
$balance->pushGatewayCredit(Money::of('40.00', 'GBP'), CreditOrigin::of(CreditSource::Goodwill), $providerCustomer);

// later, from a webhook
$balance->ingestGatewayApplication(Money::of('25.00', 'GBP'), $providerInvoice, 'evt_123');

$balance->gatewayMirrorIn(Currency::of('GBP'));   // £15.00
```

The provider is authoritative for its own balance, so `ingestGatewayApplication()` never refuses a real
amount. It always records the fact, ignores a redelivered gateway event id, and if the provider applied
more than the mirror showed, sets the mirror to zero and also records
`billing.balance.mirror_discrepancy_detected`. `reconcileMirror()` records the same event whenever the fetched
figure differs from the mirror.

The mirror is never corrected automatically, and **no saga consumes
`billing.balance.mirror_discrepancy_detected`**. Route it to whoever investigates balance drift in your
business: an alert, a queue, a report.

The internal balance and the mirror are separate compartments. Credit in one cannot be spent from the
other.

## Balance-first collection

When an order is placed, `OrderSettlementProcess` tries to fund it from stored credit before asking for
a payment. It asks your runner for an `AvailableBalance` fact for the order (which balance to draw on,
and how much is available), then emits an `ApplyBalanceToOrder` command for the smaller of that and the
amount owed. When `billing.balance.applied_to_order` comes back, it allocates the application to the order.

There is no shipped port for this fact. Resolve it from your own customer-balance projection and answer
with `ProcessFacts::forBalances()`. If a customer has no credit, answer with a zero `AvailableBalance`
(naming the balance id you would draw on) rather than leaving the order out: an unanswered order is treated as "unknown", and the saga will ask
again rather than assume there is nothing to spend. [Integration](../integration.md) covers fact
resolution. Set `settlesShortfalls` on the answer for a balance that
[settles what is owed from new credit](#settling-what-is-owed-from-new-credit), and the saga records a
claim for whatever the balance cannot cover.

## A top-up charged back

A top-up funds no order, so when the scheme takes it back there is no allocation to reverse. The money
has still gone, and usually some of it has been spent. `PrepaymentChargebackProcess` (see
[process managers](process-managers.md#top-up-chargebacks-prepayment_chargeback)) recovers it from the balance the top-up
was credited to:

```php
$balance->recoverChargeback(
    PaymentId::fromString('pay-top-up-1'),
    'evt_dispute_1',               // the gateway event id on billing.payment.disputed
    Money::of('20.00', 'GBP'),     // the scheme's claim
);

$balance->internalAvailableIn(Currency::of('GBP'));   // what was left of the top-up is gone
$balance->chargebackOwedIn(Currency::of('GBP'));      // and what had been spent is owed
```

With £4 left of a £20 top-up, `billing.balance.chargeback_recovered` records `recovered` £4 and
`outstanding` £16. The balance gives up what it holds and **never goes negative**: what the customer
has already spent is a debt, kept apart as `chargebackOwedIn()` and carried in the ledger as
`accounts_receivable`. Chargeback debt is separate from claims: it is a debt the balance itself
carries, where a claim only settles an order's receivable.

**Only card cash is taken back.** The balance gives up as much of the claim as the card cash it holds
covers, the same money a withdrawal could pay back. Goodwill, a credit note or a refund to balance is
credit you granted, not money the customer paid in, so a chargeback never takes it: with £5 of card
cash and £15 of goodwill on the balance, a £20 chargeback recovers £5 and records £15 owed, and the
goodwill stays spendable. A top-up counts as card cash only when it was credited naming its charge
(`CreditOrigin::prepaymentFor($payment, $charge, $capture)`), as the top-up handler should. Nothing is dropped, because the two halves always add up to the claim. This
is not the refuse-rather-than-cap rule broken: the scheme has already taken the money, so the claim
is not a request you could resize, and refusing it would leave the loss recorded against nobody.

If the dispute is won, `restoreChargebackRecovery($paymentId, $dispute)` undoes it exactly:
`billing.balance.chargeback_recovery_restored` puts the £4 back on the balance and clears the £16 owed.

Only a top-up credited to the internal balance is recovered. Credit pushed to a provider-held balance
(`pushGatewayCredit()`) is the provider's to give back, so the saga does not follow it.

Both are idempotent on the payment and dispute, so a redelivered command records nothing. Restoring a
recovery the balance never recorded throws. A balance that
[settles shortfalls from new credit](#settling-what-is-owed-from-new-credit) takes what is owed from the
next credit; otherwise invoice it or write it off, as your terms say.

## Settling what is owed from new credit

A prepaid customer can owe more than their balance holds: usage placed while the balance was empty, or
a top-up charged back after it was spent. Opt the balance in, and each new credit pays what is owed
before any of it can be spent or withdrawn:

```php
$balance->settleShortfallsFromCredit();       // billing.balance.shortfall_settlement_enabled
$balance->settlesShortfallsFromCredit();      // true
$balance->stopSettlingShortfallsFromCredit(); // billing.balance.shortfall_settlement_disabled
```

Both are no-ops when the balance is already in that state. Turning it on does not touch credit already
on the balance; only credit that arrives afterwards settles anything. With it off, `credit()` behaves
exactly as it always has.

**Debt you already collected, or gave up on.** Nothing on the balance knows that you invoiced the
customer for what a chargeback left owed, or wrote it off. Record it before you opt in, or the next
credit collects it again. Each names the reference you hold it under (the invoice, the receipt, the
write-off), and recording the same amount again under the same reference for the same recovery records
nothing, so a redelivered command is safe; another amount under it is refused:

```php
$balance->recordOwedPaidElsewhere($topUpPaymentId, $disputeEventId, Money::of('10.00', 'GBP'), 'inv-0042');
$balance->writeOffOwed($topUpPaymentId, $disputeEventId, Money::of('5.00', 'GBP'), 'wo-0007');
$balance->chargebackOwedIn(Currency::of('GBP'));   // £15.00 less
```

`billing.balance.chargeback_owed_paid_elsewhere` and `billing.balance.chargeback_owed_written_off` each lower
`chargebackOwedIn()`, and so `owedIn()`,
so withdrawals are no longer held back for it, and no later credit settles it. More than the recovery
still owes, or a recovery the balance never recorded or has already restored, throws a
`DomainException`; an empty reference throws an `InvalidArgumentException`. If the dispute is won
afterwards, the restoration names what was paid under `paid_elsewhere`, for you to give back the way you
took it, and what was written off under `written_off`, which goes back to nobody.

**Claims.** A claim is an instruction to settle an order's receivable from credit, not the receivable
itself. The order's receivable, which the ledger holds, stays the authoritative record of what is owed;
the claim only manages how it is settled. The balance holds just what each claim still has to settle,
so nothing is counted twice, and the balance itself never goes below zero.

When `OrderSettlementProcess` draws on a balance that settles shortfalls, its draw is a
claim: it commands `RecordBalanceShortfall` for everything the order has left to fund. In one write the
balance records `billing.balance.shortfall_recorded` (the order, the amount, and a `sequence` number saying in
which order claims were recorded) and pays what it holds at once, in the order new credit would: what
chargebacks left owed, then older open claims, and this claim last. Because the balance decides from
what it holds at that moment, no credit can land between a claim and a draw, and two orders planned on
the same credit each claim what the other left. One claim per order; recording again for the same order
records nothing.

**No limit yet, and what that will mean.** A balance that opted in and has no limit recorded holds
claims without limit, and keeps meaning that once limits exist. A limit you configure will cap the
total the balance is responsible for settling (chargeback debt and claims together), never each order
on its own, and may refuse a claim that would exceed it. That refusal is reserved as
`billing.balance.shortfall_refused`; the core does not record it yet. A balance that never opted in holds no
claim for later credit.

A balance you opted out after the saga read it still answers, because the saga waits for the claim: it
records the claim, draws what it holds for that order alone, and releases the claim in the same write,
with the reason `opted_out`.

```php
$balance->recordShortfall(OrderId::fromString('order-1'), Money::of('10.00', 'GBP'));
// with £4 on the balance: billing.balance.shortfall_recorded £10, billing.balance.applied_to_order £4 (settles_shortfall)
$balance->shortfallOutstandingFor(OrderId::fromString('order-1'));   // Some(£6.00)
$balance->claimsOutstandingIn(Currency::of('GBP'));                   // £6.00 across every open claim
$balance->owedIn(Currency::of('GBP'));                                // chargeback debt plus that
```

While `owedIn()` is above zero the customer cannot withdraw, so an open claim holds back a cash-out as
chargeback debt does.

**Settling.** Each `credit()` then pays, in the same write and in the credit's currency:

1. what chargebacks left owed (`chargebackOwedIn()`), one `billing.balance.chargeback_owed_settled` per recovery, oldest
   first;
2. each open claim, one `billing.balance.applied_to_order` with `settles_shortfall` set per order, oldest first.

Debt comes first. The scheme has already taken that money and nothing else collects it, and while it
is owed the customer cannot withdraw; an unpaid order still has its payment window and other ways to be
paid. The credit can pay part of one item and nothing of those after it, and it never pays more than its
own amount. Each payment is a spend, so it draws other credit before card cash, exactly as
`applyToOrder()` does.

```php
// The customer owes £16 from a chargeback, and £4 for order-1. They top up £30.
$balance->credit(Money::of('30.00', 'GBP'), CreditOrigin::prepaymentFor($payment, $charge, $capture));
// billing.balance.credited £30, billing.balance.chargeback_owed_settled £16, billing.balance.applied_to_order £4 (settles_shortfall)
$balance->internalAvailableIn(Currency::of('GBP'));   // £10.00
$balance->owedIn(Currency::of('GBP'));                // £0.00
```

A settling `billing.balance.applied_to_order` is allocated by the order's settlement saga. A redelivered credit is
a no-op (see [crediting](#crediting)), so it settles nothing twice. If a recovery's dispute is later won,
the restoration gives back what the balance gave up and what later credit paid towards the debt.

Each settling application carries an `application` identity: `shortfall:{order id}:{n}` for the claim's
nth payment, so two credits paying one claim are told apart and a replay derives the same names. The
`shortfall:` prefix is reserved: `applyToOrder()` refuses an identity that starts with it. The identity is
stored on the event and its shape is permanent.

Only settlements come off a claim. Credit you apply to the order by hand does not: the saga releases the
claim when it sees such an application, and leaves the application for you to allocate.

**Releasing.** As soon as other money reaches the order (a one-shot card payment the saga follows, credit
applied by hand from any balance, a lender's advance), or the order is paid, the saga commands
`ReleaseBalanceShortfall` with a reason. `releaseShortfall()` always answers a claim it still
holds with `billing.balance.shortfall_released`, naming the `reason`, what was still `outstanding` (zero when it
was all settled) and everything that `settled` it. A settlement recorded before the release can reach
the saga after it, so the saga closes the claim once it has seen settlements worth `settled`. The rest of
the order is then collected like any other order's. Releasing a claim already closed, or an order with no
claim, records nothing.

| `reason` | When |
|---|---|
| `paid_elsewhere` | the order was paid by money other than this balance |
| `superseded` | other money reached the order while it was still being collected |
| `opted_out` | the balance does not settle shortfalls, so it releases in the same write as the claim |
| `order_final` | the order is final; the saga never sends it, but you may, when you release a claim yourself |

A release closes the instruction, never the receivable: the ledger still holds whatever the order owes.

**An order whose remainder is claimed on the balance stays open while the claim does.** If the claim is
still open when the payment deadline fires, the saga does not ask the order to expire. It keeps
collecting, so the next credit that settles the claim is allocated and the order is paid. The claim
ends only with an explicit outcome: paid, released because other money paid the order, or written off.
If you expire or cancel the order yourself while the claim still has something outstanding, the saga
does not release it either: the claim stays open, and so does the saga, until you write it off. The
order's allocation is closed, so a settlement that still arrives is recorded whole as an overpayment
for you to give back, and no credit goes unaccounted for.

**Writing a claim off.** When you give up the receivable a claim is settling, close the claim with
`writeOffShortfall()`. It records `billing.balance.shortfall_written_off` with what was `outstanding`, what had
`settled` it and your `reference`, and no later credit settles it. It posts nothing: the loss is on the
order's receivable, so post a `write_off` against the order in the ledger. The order's saga treats the
write-off as the claim's closure. If the payment deadline has passed, the saga then asks the order to
expire, and releases nothing: the write-off is the outcome.

```php
$balance->writeOffShortfall(OrderId::fromString('order-1'), 'wo-0012');
// billing.balance.shortfall_written_off: outstanding £6.00, settled £4.00, reference wo-0012
```

Writing off again under the same reference records nothing. An order with no open claim with something
outstanding, including one released or written off under another reference, throws a `DomainException`;
an empty reference an `InvalidArgumentException`. Stamp the fact with the order's correlation, as for a
release by hand, so the order's saga sees it.

The release is asynchronous. A credit that lands before it still pays the claim; the saga allocates
that payment, and Allocation spills any excess as an overpayment for you to refund or credit back. A
credit proposal alone releases nothing, because the lender may still decline and the order can be
claimed only once.

Only `credit()` settles. A won dispute's restoration, a reversed application and a failed withdrawal put
credit back without settling anything, and credit pushed to a provider-held balance
(`pushGatewayCredit()`) is out of scope.

## The ledger side

The balance aggregate records balance movements. It does not post to the ledger. Your handler builds a
ledger `Transaction` for each movement that matters and posts it. Under `DefaultPostingPolicy` and
`DefaultChartOfAccounts`, every credit credits `customer_balance:internal` and debits whoever funded
it:

| Credit source | Transaction type | Entry |
|---|---|---|
| overpayment, prepayment | `balance_credit` | `Dr accounts_receivable / Cr customer_balance:internal` |
| goodwill | `goodwill_credit` | `Dr goodwill_credits / Cr customer_balance:internal` |
| credit note | `credit_note` | `Dr credit_notes / Cr customer_balance:internal` (and relieves any tax it carries) |
| refund to balance | `refund_to_balance` | `Dr refunds / Cr customer_balance:internal` |

Spending credit on an order is a `balance_debit`, the reverse of `balance_credit`:
`Dr customer_balance:internal / Cr accounts_receivable`.

Paying unused credit back to the customer through the gateway is a `balance_payout`:
`Dr customer_balance:internal / Cr gateway_clearing:{provider}`. It repays what you owe, so income and
receivables do not move. Post the one `producedWithdrawalTransaction()` returns once the withdrawal is
paid. Its id is `balance_payout:{balance id}:{withdrawal id}`, so a redelivered confirmation cannot post it twice. A declined
withdrawal posts nothing.

`CreditSource::toLedgerTransactionType()` gives you the right `TransactionType` for a source. For a
credit raised by `billing.order.netted_to_credit`, use `CreditNoteTransactionFactory::forNettedCredit()`, which
also carries the tax the credit relieves. The [ledger guide](ledger.md) has the details.

A top-up's chargeback is first posted like any other (`chargeback`, from `billing.payment.disputed`). Its
recovery then moves it from the business's losses to the customer, and applies what the balance held
against it. `ChargebackRecoveryTransactionFactory` builds both transactions from the balance's event:

```php
use JoelButcher\Billing\Core\CustomerBalance\ChargebackRecoveryTransactionFactory;

// For billing.balance.chargeback_recovered: £4 recovered, £16 outstanding.
$transactions = ChargebackRecoveryTransactionFactory::forRecovery(
    $recovered,
    $balanceId,
    $disputeRef,
    TransactionId::fromString('txn-recovery-raised'),
    TransactionId::fromString('txn-recovery-applied'),
    $occurredAt,
);

foreach ($transactions as $transaction) {
    $ledger->recordTransaction($transaction, $policy->post($transaction, $chart))->expect('the period is open');
}
```

| Transaction | Entry | Amount |
|---|---|---|
| `chargeback_recovery` | `Dr accounts_receivable / Cr chargebacks` | the whole claim (£20) |
| `balance_debit` | `Dr customer_balance:internal / Cr accounts_receivable` | what the balance gave up (£4), left out when zero |

`chargebacks` is back where it was before the dispute, and `accounts_receivable` holds the £16 the
customer owes. `forRestoration()` builds the mirror image for `billing.balance.chargeback_recovery_restored`:
`chargeback_recovery_reversal` for the whole claim and `balance_credit` for what goes back. Post it
beside the `chargeback_reversal` for the money the scheme returns.

Debt you write off is posted with `forOwedWriteOff()`: a `write_off`, `Dr bad_debt / Cr
accounts_receivable`. When the dispute is won, the whole-claim reversal takes that part off
`accounts_receivable` again, so post `forRestoredWriteOff()` beside `forRestoration()`: a
`write_off_reversal`, `Dr accounts_receivable / Cr bad_debt`, which gives back the loss. Debt paid
elsewhere is yours to post as you received it; after the restoration, `accounts_receivable` holds it as
what you owe the customer back.

When new credit pays what a recovery left owed, `forOwedSettlement()` builds the `balance_debit` for
`billing.balance.chargeback_owed_settled`: `Dr customer_balance:internal / Cr accounts_receivable`, the same entry
as the part of the recovery the balance could pay at the time. A settling `billing.balance.applied_to_order` is
the `balance_debit` you post for any spend on an order.

## Events

| Event name | Class | Recorded when |
|---|---|---|
| `billing.balance.credited` | `BalanceCredited` | `credit()` |
| `billing.balance.debited` | `BalanceDebited` | `debit()`, and `debitFor()`, which also names the charge |
| `billing.balance.applied_to_order` | `BalanceAppliedToOrder` | `applyToOrder()` succeeds, or `credit()` pays an open claim (`settles_shortfall`) |
| `billing.balance.application_reversed` | `BalanceApplicationReversed` | `reverseApplication()` |
| `billing.balance.gateway_credit_pushed` | `BalanceGatewayCreditPushed` | `pushGatewayCredit()` |
| `billing.balance.gateway_application_ingested` | `BalanceGatewayApplicationIngested` | `ingestGatewayApplication()` |
| `billing.balance.mirror_discrepancy_detected` | `BalanceMirrorDiscrepancyDetected` | the mirror disagrees with the provider |
| `billing.balance.withdrawal_requested` | `BalanceWithdrawalRequested` | `requestWithdrawal()` reserves the money |
| `billing.balance.withdrawal_submitted` | `BalanceWithdrawalSubmitted` | `submitWithdrawal()` |
| `billing.balance.withdrawal_paid` | `BalanceWithdrawalPaid` | `markWithdrawalPaid()` |
| `billing.balance.withdrawal_failed` | `BalanceWithdrawalFailed` | `failWithdrawal()` puts the money back |
| `billing.balance.chargeback_recovered` | `BalanceChargebackRecovered` | `recoverChargeback()` |
| `billing.balance.chargeback_recovery_restored` | `BalanceChargebackRecoveryRestored` | `restoreChargebackRecovery()` |
| `billing.balance.chargeback_owed_settled` | `BalanceChargebackOwedSettled` | `credit()` pays what a recovery left owed |
| `billing.balance.chargeback_owed_paid_elsewhere` | `BalanceChargebackOwedPaidElsewhere` | `recordOwedPaidElsewhere()` |
| `billing.balance.chargeback_owed_written_off` | `BalanceChargebackOwedWrittenOff` | `writeOffOwed()` |
| `billing.balance.shortfall_settlement_enabled` | `BalanceShortfallSettlementEnabled` | `settleShortfallsFromCredit()` |
| `billing.balance.shortfall_settlement_disabled` | `BalanceShortfallSettlementDisabled` | `stopSettlingShortfallsFromCredit()` |
| `billing.balance.shortfall_recorded` | `BalanceShortfallRecorded` | `recordShortfall()`, followed in the same write by what the balance holds paying debt, older claims and then this one; on a balance that does not settle shortfalls, by its draw and its release |
| `billing.balance.shortfall_released` | `BalanceShortfallReleased` | `releaseShortfall()` closes a claim, even one already settled, with its `reason` |
| `billing.balance.shortfall_written_off` | `BalanceShortfallWrittenOff` | `writeOffShortfall()` closes an open claim because you gave up its receivable |

Event classes live in `Core\CustomerBalance\Event`. Command DTOs (`CreditBalance`,
`ApplyBalanceToOrder`, `DebitBalance`, `ReverseApplication`, `PushGatewayCredit`,
`IngestGatewayApplication`, `ReconcileMirror`, `DebitBalanceForCharge`, `RequestBalanceWithdrawal`,
`SubmitBalanceWithdrawal`, `MarkBalanceWithdrawalPaid`, `FailBalanceWithdrawal`, `RecoverChargeback`,
`RestoreChargebackRecovery`, `SettleShortfallsFromCredit`, `StopSettlingShortfallsFromCredit`,
`RecordBalanceShortfall`, `ReleaseBalanceShortfall`, `RecordOwedPaidElsewhere`, `WriteOffOwed`) live in `Core\CustomerBalance\Command`.

## What it refuses

| Case | Outcome |
|---|---|
| `applyToOrder()` for more than the balance in that currency | `Err(BalanceRejection)` with reason `insufficient_balance`; nothing recorded |
| A credit, gateway credit or gateway application of zero or less | `DomainException` |
| `debit()` for more than the internal balance in that currency | `DomainException` |
| `reverseApplication()` for an order never applied to, or for more than was applied in that currency | `DomainException` |
| `CreditOrigin::of(CreditSource::RefundToBalance)` | `InvalidArgumentException`: use `CreditOrigin::refundToBalance()` |
| Crediting a refund that was already credited | ignored, nothing recorded |
| Ingesting a gateway event id already ingested | ignored, nothing recorded |
| `recoverChargeback()` for a claim of zero or less | `DomainException` |
| `recoverChargeback()` for more card cash than the balance holds | not refused: the rest is recorded as owed |
| `recoverChargeback()` or `restoreChargebackRecovery()` already recorded for that payment and dispute | ignored, nothing recorded |
| `restoreChargebackRecovery()` for a recovery never recorded | `DomainException` |
| `recordShortfall()` for zero or less | `DomainException` |
| `recordShortfall()` for an order already claimed | ignored, nothing recorded |
| `releaseShortfall()` for a claim already closed, or an order never claimed | ignored, nothing recorded |
| `writeOffShortfall()` for an order with no open claim with something outstanding | `DomainException` |
| `writeOffShortfall()` with an empty reference | `InvalidArgumentException` |
| `writeOffShortfall()` again under the same reference | ignored, nothing recorded |
| `applyToOrder()` naming an identity that starts with `shortfall:` | `DomainException`: the prefix is reserved for settlements |
| `recordOwedPaidElsewhere()` or `writeOffOwed()` for zero or less, more than the recovery still owes in that currency, or a recovery never recorded | `DomainException` |
| `recordOwedPaidElsewhere()` or `writeOffOwed()` with an empty reference | `InvalidArgumentException` |
| `recordOwedPaidElsewhere()` or `writeOffOwed()` again under the same reference for the same recovery and amount | ignored, nothing recorded |
| `recordOwedPaidElsewhere()` or `writeOffOwed()` under a reference already used for that recovery with another amount | `DomainException` |
| `credit()` while settling shortfalls, for more than is owed | not refused: it pays what is owed and the rest is spendable |
