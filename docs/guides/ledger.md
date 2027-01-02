# Ledger

The ledger is a double-entry journal. Every money fact in the package can be turned into a journal
entry, and every entry must balance in each currency or it is refused. Nothing is ever edited: a mistake
is corrected with a reversing entry.

The journal itself comes from [`joelbutcher/ledger`](https://github.com/joelbutcher/ledger-php), a
separate package billing builds on. The aggregate is `JoelButcher\Ledger\Infra\Ledger`, the interface
is `JoelButcher\Ledger\Contracts\LedgerAggregateRoot`, and the
[ledger's guide](https://github.com/joelbutcher/ledger-php/blob/main/docs/guide.md) covers entries, periods, reversals and storage in general terms. This
page covers what billing adds on top: its transactions and transaction types, charts, posting and
placement policies, tax and agency. Every rule on this
page also has a worked scenario in [`features/ledger.feature`](../../features/ledger.feature) (plain-English scenarios, written in Gherkin and run by the test suite with Behat).

- [How it fits together](#how-it-fits-together)
- [Opening a ledger and posting](#opening-a-ledger-and-posting)
- [Journal entries](#journal-entries)
- [Transactions](#transactions)
- [Charts of accounts](#charts-of-accounts)
- [Posting policies](#posting-policies)
- [Placement policies](#placement-policies)
- [Tax](#tax)
- [A corrective document that nets to credit](#a-corrective-document-that-nets-to-credit)
- [Money from and back to a lender](#money-from-and-back-to-a-lender)
- [Write-offs](#write-offs)
- [Accounting periods](#accounting-periods)
- [Correcting a mistake](#correcting-a-mistake)
- [Agency](#agency)
- [Who posts what](#who-posts-what)
- [Events](#events)
- [What it refuses](#what-it-refuses)

---

## How it fits together

The ledger does not watch the other contexts. Your handlers react to their events, build the journal
entry, and hand it to the ledger. Three pluggable pieces decide what the entries look like:

| Interface | Decides | Shipped |
|---|---|---|
| `ChartOfAccounts` | Which account each accounting role maps to. | `DefaultChartOfAccounts`, `AgencyChartOfAccounts`, `SegregatedAgencyChartOfAccounts` |
| `HoldingBasisRouting` | Which basis a transaction's money is held on, for the segregated chart. | `SingleBasis`, `BasisPerProvider` |
| `PostingPolicy` | Which journal entry a `Transaction` produces. | `DefaultPostingPolicy`, wrapped by the `PostingPolicies` registry |
| `PlacementPolicy` | Where an order's revenue lands when it is placed. | `DefaultPlacementPolicy`, `DeferredRevenuePlacementPolicy` |

There are two kinds of posting:

- **A transaction**: a money movement such as a charge, a refund or a payout. You build a `Transaction`
  (usually with one of the shipped factories), turn it into a `JournalEntry` with a posting policy, and
  call `recordTransaction()`.
- **An entry with no transaction**: an accounting fact with no money movement, such as an order's
  placement (receivable against revenue). You build the `JournalEntry` (for a placement, with a
  placement policy) and call `recordEntry()`.

## Opening a ledger and posting

```php
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\DefaultPlacementPolicy;
use JoelButcher\Billing\Core\Ledger\PostingPolicies;
use JoelButcher\Billing\Core\Payments\PaymentTransactionFactory;
use JoelButcher\Ledger\Contracts\JournalSource;
use JoelButcher\Ledger\Contracts\LedgerId;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Infra\Ledger;

$ledger = Ledger::open(LedgerId::fromString('ledger-main'));
$chart = new DefaultChartOfAccounts();

// 1. The order was placed: receivable against revenue and tax
$source = JournalSource::fromEvent('billing.order.placed:order-1');

// $placed is the OrderPlaced event
$placement = new DefaultPlacementPolicy()->postPlacement($source, $placed->placedAt, $placed->totals, $chart);

if ($placement->isSome()) {
    $ledger->recordEntry($source, $placement->expect('checked above'))
        ->expect('the period is open');   // in production, handle Err(ClosedAccountingPeriod)
}

// 2. The payment was captured: gateway clearing against receivable
$transaction = PaymentTransactionFactory::fromCaptured(
    $captured,                                  // the PaymentCaptured event
    TransactionId::fromString('txn-pay-1'),
    PaymentId::fromString('pay-1'),
);

$ledger->recordTransaction($transaction, PostingPolicies::default()->post($transaction, $chart))
    ->expect('the period is open');

$ledgers->persist($ledger);
```

For a £120.00 order with £20.00 of tax, paid by card through a provider called `acme`, that produces:

| Entry | Debit | Credit |
|---|---|---|
| placement | `accounts_receivable` £120.00 | `revenue` £100.00, `tax_liability:vat_standard` £20.00 |
| charge | `gateway_clearing:acme` £120.00 | `accounts_receivable` £120.00 |

[`examples/02-pay-an-order.php`](../../examples/02-pay-an-order.php) runs this end to end, and
[getting started](../getting-started.md) walks through it.

Both `recordTransaction()` and `recordEntry()` return `Result<JournalSource, ClosedAccountingPeriod>`.
The only expected refusal is an entry dated inside a closed period (see
[accounting periods](#accounting-periods)); everything else that can go wrong is a wiring mistake and
throws.

Each `JournalSource` can be recorded **once**. A second entry for the same source throws, because it would
double-post. `SourceAlreadyPosted` means the same posting is already in the stored books, so a redelivered
message can be acknowledged. `SourcePostedDifferently` means the source posted different money, and
`LedgerNotReloaded` that this same object recorded it and may not have been saved: load the ledger again.
Neither of those may be acknowledged. Your handlers must therefore be idempotent per source:
check your own record of what has been posted, or treat the ledger write as the step your outbox
deduplicates. A stable source reference, such as `billing.order.placed:{orderId}` for an event or the
`TransactionId` for a transaction, makes that easy.

The ledger opens accounts as it first sees them (`billing.ledger.account_opened`) and refuses to see the same
account code later with a different `AccountType`.

## Journal entries

```php
use JoelButcher\Ledger\Contracts\JournalEntry;
use JoelButcher\Ledger\Contracts\JournalLine;
use Psl\Collection\Vector;

$entry = JournalEntry::of($source, $occurredAt, new Vector([
    JournalLine::debit($chart->deferredRevenue(), Money::of('7.50', 'GBP')),
    JournalLine::credit($chart->revenue(), Money::of('7.50', 'GBP')),
]));
```

- `JournalEntry::of()` sums debits and credits **per currency** and throws `UnbalancedJournalEntry` on
  any difference, or when there are no lines. There is no tolerance and no rounding allowance.
- `JournalLine` amounts are strictly positive. Direction is the side, never the sign.
- A source is either `JournalSource::fromTransaction(TransactionId)` (use it only through
  `recordTransaction()`) or `JournalSource::fromEvent(string $reference)` (use it with `recordEntry()`).

These rules belong to the ledger package; its
[guide § Journal entries](https://github.com/joelbutcher/ledger-php/blob/main/docs/guide.md#journal-entries) has the details.

You rarely build entries by hand. The policies below do it for you. Hand-built entries are for facts the
core has no policy for, such as releasing deferred revenue.

## Transactions

A `Contracts\Ledger\Transaction` is one money movement. It is billing's implementation of the ledger's
`Transaction` interface, and carries what billing needs on top of it: the provider's `ExternalRef` and a
per-code tax breakdown.

```php
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Payout;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Ledger\Contracts\Provenance;

$payout = new Transaction(
    id: TransactionId::fromString('txn-po-1'),
    type: new Payout(),
    money: Money::of('500.00', 'GBP'),                                            // always positive
    externalRef: new ExternalRef(Provider::fromString('acme'), 'payout', 'po_123'), // the provider's reference
    provenance: new Provenance(ProvenanceType::Settlement, 'set-1'),               // what in the core produced it
    occurredAt: $paidOutAt,
);
```

- **The amount is always positive.** The transaction type carries the direction.
- **The type is an object**, a class under `Contracts\Ledger\TransactionTypes` such as `Charge`,
  `Refund` or `Payout`. Each type declares the two accounts it moves money between and which way. See
  [reference/transaction-types.md](../reference/transaction-types.md) for all of them.
- **Provenance is the ledger's open value object.** Billing's kinds are the `ProvenanceType` cases, but
  `$provenance->type` holds the stored string. Compare with `$provenance->is(ProvenanceType::Settlement)`.
- **The `ExternalRef`'s provider decides the dimensioned accounts.** A charge through `acme` posts to
  `gateway_clearing:acme`, a fee to `gateway_fees:acme`, and so on.
- **Only a type that records or reverses a supply can carry tax.** `Refund`, `RefundToBalance`,
  `RefundToLender`, `CreditNote` and `PriceReduction` implement `ReversesSupply`; `AdditionalCharge`
  and `RefundReversal` implement `RecordsSupply`. They accept a per-code tax breakdown as the last constructor argument. Any
  other type given taxes throws. See [tax](#tax).

**Only registered types are recorded.** `recordTransaction()` refuses any type that is not registered
in `TransactionTypeNames::default()`. To change how a shipped type posts, override its posting policy
(below). For a movement no shipped type describes, register a type of your own, with a wire name
starting `x_`, at boot: see [Extending](../extending.md#adding-your-own-transaction-types).

`TransactionTypes\PrincipalRemittance` posts only against a chart with a principal account, the agency
chart. On any other chart, posting it throws `UnsupportedTransactionType`. See
[agency](#agency).

## Charts of accounts

A `ChartOfAccounts` maps each accounting role to an `AccountReference` (a code plus an `AccountType`).
It has 19 methods:

| Method | `DefaultChartOfAccounts` code | Type |
|---|---|---|
| `accountsReceivable()` | `accounts_receivable` | asset |
| `gatewayClearing(Provider)` | `gateway_clearing:{provider}` | asset |
| `lenderClearing(Provider)` | `lender_clearing:{lender}` | asset |
| `bank(string)` | `bank:{ref}` | asset |
| `revenue()` | `revenue` | income |
| `deferredRevenue()` | `deferred_revenue` | liability |
| `revenueForCategory(string)` | `revenue:{category}` | income |
| `gatewayFees(Provider)` | `gateway_fees:{provider}` | expense |
| `disputeFees(Provider)` | `dispute_fees:{provider}` | expense |
| `customerBalance(string)` | `customer_balance:{residency}` | liability |
| `taxLiability(string)` | `tax_liability:{code}` | liability |
| `badDebt()` | `bad_debt` | expense |
| `waivers()` | `waivers` | expense |
| `goodwillCredits()` | `goodwill_credits` | expense |
| `creditNotes()` | `credit_notes` | contra-income |
| `refunds()` | `refunds` | contra-income |
| `chargebacks()` | `chargebacks` | contra-income |
| `clawbacks()` | `clawbacks` | contra-income |
| `commissionIncome(Provider)` | `commission_income:{counterparty}` | income |

`AgencyChartOfAccounts` implements the same methods with a few different codes (`revenue()` is
`fee_income`, `deferredRevenue()` is `deferred_fee_income`, `bank()` is `held_money_bank:{ref}`) and
adds `principalCreditor(Provider)` (`principal_creditor:{principal}`), `principalTaxCreditor(Provider)`
(`principal_tax_creditor:{principal}`, liability) and `feeIncome()` through the `AgencyChart` interface. Read
[agency](#agency) before you use it.

To use your own account codes, implement `ChartOfAccounts`. See [extending](../extending.md).

## Posting policies

A `PostingPolicy` turns a `Transaction` into a `JournalEntry`:

```php
interface PostingPolicy
{
    public function post(Transaction $transaction, ChartOfAccounts $accounts): JournalEntry;
}
```

`DefaultPostingPolicy` posts every type the same way: one debit and one credit for the whole amount,
using the two accounts the type declares, the right way round for its direction. When the transaction
carries tax, the debit side is split by tax code (see [tax](#tax)). Money moving through a customer
balance uses the `internal` residency, so the account is `customer_balance:internal`.

### Routing payouts to a bank account

A payout debits a bank account. Which one is decided by a `PayoutBankRouting` you give the policy:

```php
use JoelButcher\Billing\Core\Ledger\BankPerCurrency;
use JoelButcher\Billing\Core\Ledger\DefaultPostingPolicy;
use JoelButcher\Billing\Core\Ledger\SingleBank;
use JoelButcher\Billing\Core\Ledger\SingleBasis;

new DefaultPostingPolicy();                                  // SingleBank('default'): every payout to bank:default
new DefaultPostingPolicy(new SingleBank('ops-account'));     // every payout to bank:ops-account
new DefaultPostingPolicy(new BankPerCurrency([               // one account per currency
    'GBP' => 'acme_bank_gbp',
    'EUR' => 'acme_bank_eur',
]));
```

`BankPerCurrency::route('USD', 'acme_bank_usd')` returns a new routing with one more currency. A payout in
a currency with no route throws `UnroutablePayout` ("No payout bank is routed for USD."), rather than
landing in the wrong account.

### The registry

`PostingPolicies` picks a policy per transaction type, falling back to one policy for everything else:

```php
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Fee;

$policies = PostingPolicies::withFallback(new DefaultPostingPolicy(new BankPerCurrency(['GBP' => 'acme_bank_gbp'])))
    ->override(new Fee(), new MyFeePostingPolicy());

$entry = $policies->post($transaction, $chart);
```

`PostingPolicies::default()` uses `DefaultPostingPolicy` (with `SingleBank`) for every type. Overrides
are keyed by the type's wire name, so any instance of the type finds the same policy. If you override
`CreditNote`, `Refund` or `RefundToBalance`, your policy must post `Transaction::$taxes` too, or the
tax liability will be overstated.

## Placement policies

When an order is placed, a `PlacementPolicy` turns its `OrderTotals` into the placement entry:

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

| Policy | Placement entry |
|---|---|
| `DefaultPlacementPolicy` | `Dr accounts_receivable` gross / `Cr revenue` net / `Cr tax_liability:{code}` per code |
| `DeferredRevenuePlacementPolicy` | the same, but the net goes to `deferred_revenue` instead of `revenue` |

The policy returns `None` when the placement moved no money at all, for example a corrective document
whose charges and credits cancel exactly. There is no balanced entry with no lines, so there is nothing
to post, and that is a normal outcome. The order is still placed.

**Releasing deferred revenue is yours.** `DeferredRevenuePlacementPolicy` parks the net in
`deferred_revenue`. Nothing in the core moves it to `revenue` over time. Post that recognition yourself,
on whatever schedule your accounting uses, with a hand-built entry:

```php
$source = JournalSource::fromEvent('revenue.recognised:order-1:2026-02');

$ledger->recordEntry($source, JournalEntry::of($source, $monthEnd, new Vector([
    JournalLine::debit($chart->deferredRevenue(), Money::of('7.50', 'GBP')),
    JournalLine::credit($chart->revenue(), Money::of('7.50', 'GBP')),
])))->expect('the period is open');
```

Tax is never deferred. It is owed from the moment of supply, so both placement policies credit the tax
liability at placement.

## Tax

The ledger keeps one liability account per tax code: `tax_liability:vat_standard`, `tax_liability:vat_reduced`
and so on. The code comes from the order's `TaxLine`s. The ledger never computes tax; it posts the
amounts the order froze.

A tax code can be any non-empty string, and it is compared exactly: `vat_standard` and `VAT_STANDARD`
are two different liabilities. Because the code becomes part of an account name in permanent history,
pick one format and keep it. These docs use lower snake case.

**At placement**, each code's total is credited to its liability. A mixed basket owes each code
separately:

| Line | Amount |
|---|---|
| `Dr accounts_receivable` | £126.00 |
| `Cr revenue` | £100.00 |
| `Cr tax_liability:vat_standard` | £20.00 |
| `Cr tax_liability:vat_reduced` | £6.00 |

**An order-level discount comes off revenue, not tax.** £100.00 plus £20.00 of tax, discounted by £10.00,
posts `Dr accounts_receivable 110.00 / Cr revenue 90.00 / Cr tax_liability:vat_standard 20.00`. If the tax
should fall with the discount, discount the line and restate its tax (see the
[ordering guide](ordering.md#discounts)).

**A charge outside an order raises its tax** when the transaction carries the breakdown. An
`AdditionalCharge` (a late fee, a usage overage) with taxes posts the placement's split:

```
Dr accounts_receivable     the gross
  Cr revenue               the net of tax
  Cr tax_liability:{code}  each code's tax
```

Every code on a charge must be zero or positive. You supply the tax; the ledger never works it out.

**Reversing a supply relieves its tax**, but only if the transaction carries the breakdown. A
`CreditNote`, `PriceReduction`, `Refund` or `RefundToBalance` transaction with taxes posts:

```
Dr {income side}           the net of tax (omitted if the credit is pure tax relief)
Dr tax_liability:{code}    each code's positive tax (a negative code is credited instead)
  Cr {destination}         the gross
```

That is the mirror of the placement entry, so a credit carrying exactly a supply's tax puts the
liability back where it stood.

What carries the breakdown today:

- **A credit raised by `billing.order.netted_to_credit`**: yes. `CreditNoteTransactionFactory::forNettedCredit()`
  copies the event's taxes onto the transaction. See the next section.
- **A refund**: yes, if it states its tax. A `RequestRefund` with `taxes`, bounded by the reversed
  line's position, produces a `refund` or `refund_to_balance` transaction carrying them. See
  [Refunding a taxed supply](refunds.md#refunding-a-taxed-supply). A refund that states no tax posts its
  gross whole against `refunds`, which is right for an untaxed amount. (Reversing the original
  placement entry with `reversedAs()` relieves the tax too, but only fits when the whole sale is being
  undone.)
- **A price reduction**: yes, if you give it one. `PriceReduction` lowers an unpaid receivable because
  the price was overstated (Dr `credit_notes` / Cr `accounts_receivable`), so it is the single fact for a
  price correction on an invoice not yet paid. A `WriteOff` would book the same reduction as bad debt
  and leave the tax owed.
- **A write-off or goodwill credit**: never. A bad debt or a goodwill gesture does not reduce the supply,
  so its tax stays owed. Neither type accepts a breakdown.

## A corrective document that nets to credit

A recurring invoice, adjustment or credit note whose credits exceed its charges places at a **zero
amount due** and records `billing.order.netted_to_credit` straight after `billing.order.placed`. The gross owed back is
on the second event, and every tax code the document bore is on exactly one of the two:

| `billing.order.netted_to_credit` payload key | Meaning |
|---|---|
| `credit_amount` | the gross owed back to the customer |
| `taxes` | per code, the tax inside that credit. Positive is output tax to **relieve**; negative is a charge line's tax the credit outweighed, still **owed**. Empty when the placement kept the codes (below). |

Which event carries the codes is decided at placement:

- **Usually the credit.** `billing.order.placed` carries zero totals and no codes, so `postPlacement()` returns
  `None` and you record nothing for the placement.
- **The placement, when the credit would relieve more tax than it is worth.** A taxed credit can outweigh
  an exempt charge in tax but not in value: an exempt £110.00 charge against a standard-rated -£120.00
  credit including -£20.00 of tax nets to -£10.00, yet relieves £20.00 of tax. Then `billing.order.placed` keeps the
  codes (£0.00 due, `vat_standard` -£20.00), its placement entry posts
  `Dr tax_liability:vat_standard 20.00 / Cr revenue 20.00`, and the credit is £10.00 with empty `taxes`.

**Nothing in the core consumes `billing.order.netted_to_credit`.** Until you do, the credit owed to the customer
is not booked and any tax on it is not relieved. That is a silent gap, not an error. When you hand the
credit to the customer's balance, build its ledger fact with `CreditNoteTransactionFactory` and post it
like any other transaction:

```php
use JoelButcher\Billing\Contracts\CustomerBalance\CreditOrigin;
use JoelButcher\Billing\Contracts\CustomerBalance\CreditSource;
use JoelButcher\Billing\Core\CustomerBalance\CreditNoteTransactionFactory;

// $netted is the OrderNettedToCredit event
$transaction = CreditNoteTransactionFactory::forNettedCredit(
    $netted,
    $customerBalanceId,      // the balance you credit
    $reference,              // the ExternalRef you hold the credit under
    $transactionId,
    $occurredAt,
);

$ledger->recordTransaction($transaction, $policies->post($transaction, $chart))->expect('the period is open');
$balance->credit($netted->credit->amountDue, CreditOrigin::of(CreditSource::CreditNote));
```

`DefaultPostingPolicy` books the credit and relieves its tax in one entry:

| Line | Amount |
|---|---|
| `Dr credit_notes` | the credit's net of tax (no line when the credit is pure tax relief) |
| `Dr tax_liability:{code}` | each positive code; a negative code is **credited** instead |
| `Cr customer_balance:internal` | the gross |

A return of a £120.00 item carrying £20.00 of tax therefore posts `Dr credit_notes 100.00`,
`Dr tax_liability:vat_standard 20.00`, `Cr customer_balance:internal 120.00`, and across the original sale and
the return `tax_liability:vat_standard` nets to zero.

An empty `taxes` builds an untaxed fact that posts its gross whole. That is correct: either the
document was untaxed, or its placement entry already relieved the tax. Building the credit-note
transaction yourself **without** the event's taxes would post the gross against `credit_notes` and
overstate `tax_liability:{code}` by exactly those taxes.

A zero-amount order is settled at placement, not collected: see the
[ordering guide](ordering.md#zero-amount-orders) for what that means for its paid state.

## Money from and back to a lender

A lender's money nets in `lender_clearing:{lender}`. An advance (`lender_advance`) and the commission
it pays you (`commission`) are what the lender owes; the three types below are the lender paying, and
you giving money back.

When the lender's transfer reaches your bank, record it with `LenderSettlementTransactionFactory`. It
posts `Dr bank:{bank} / Cr lender_clearing:{lender}`, the bank chosen by your `PayoutBankRouting`:

```php
use JoelButcher\Billing\Core\Ledger\LenderSettlementTransactionFactory;

$settlement = LenderSettlementTransactionFactory::forSettlement(
    TransactionId::fromString('txn-settle-2026-11'),
    Provider::fromString('acme_lender'),
    Money::of('970.00', 'GBP'),
    'STMT-2026-11',        // the lender's reference for the transfer
    $receivedAt,
);

$ledger->recordTransaction($settlement, $policies->post($settlement, $chart))->expect('the period is open');
```

Record one settlement per bank receipt. A lender usually pays many advances in one transfer, less what
it takes back, so the core does not match a settlement to the advances in it. To check the lender's
statement line by line, ingest it as a `LenderStatement` (see
[Taking in a lender's statement](financing.md#taking-in-a-lenders-statement)); the clearing account shows
what is still outstanding either way.

When a sale the lender paid for is undone (the customer withdraws, the order is cancelled), the money
goes back to the lender as a `refund_to_lender`: `Dr refunds / Cr lender_clearing:{lender}`. It
reverses a supply, so give it the tax you are giving back and the posting relieves exactly that. On the
agency chart, decide it on the placement like any other reversal (see
[Reversing a placement](#reversing-a-placement)).

When the lender takes back commission it paid you, for example after the customer settles early,
record a `commission_clawback`: `Dr commission_income:{lender} / Cr lender_clearing:{lender}`. It
changes nothing about whether the order is paid.

`lender_clearing:{lender}` goes negative when you owe the lender more than it owes you, in the same way
`gateway_clearing:{provider}` does after a refund.

## Write-offs

When a debt will not be collected, write it off with a `WriteOff` transaction. It posts
`Dr bad_debt / Cr accounts_receivable` and never touches revenue:

```php
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\WriteOff;

$writeOff = new Transaction(
    TransactionId::fromString('txn-wo-order-1'),
    new WriteOff(),
    Money::of('90.00', 'GBP'),
    new ExternalRef(Provider::fromString('internal'), 'write_off', 'order-1'),
    new Provenance(ProvenanceType::Manual, 'order-1'),
    $writtenOffAt,
);

$ledger->recordTransaction($writeOff, $policies->post($writeOff, $chart))->expect('the period is open');
```

A write-off is a failure to collect. When the business instead chooses not to collect what an order owes,
record a `ShortfallWaiver`, which posts `Dr waivers / Cr accounts_receivable` and keeps `bad_debt` clean.
See [Waiving what an order owes](allocation.md#waiving-what-an-order-owes).

Deciding when a debt is bad (after how many reminders, how long overdue) is your dunning process's job.

## Accounting periods

Closing a period signs the books off. After `closePeriod()`, the ledger refuses any entry dated before
the close, so the figures the period closed with can always be reproduced.

```php
use JoelButcher\Ledger\Contracts\AccountingPeriod;
use JoelButcher\Ledger\Contracts\ClosedAccountingPeriod;

$ledger->closePeriod(new AccountingPeriod('2026-01', Instant::of(1_769_904_000)));   // 2026-02-01T00:00Z

$ledger->recordEntry($source, $lateEntry)->match(
    err: fn (ClosedAccountingPeriod $refusal) => $this->parkForReview($refusal->message()),
    ok: fn () => null,
);
// "The ledger is closed through 2026-02-01T00:00:00Z and cannot accept an entry dated 2026-01-15T00:00:00Z."
```

- A late fact is an expected outcome, so it comes back as `Err(ClosedAccountingPeriod)` and nothing is
  recorded. Deciding which open period it belongs in is an accounting judgement; the core will not guess.
- Closes only move forward. Closing at or before the current close throws.
- Closing a period does not stop the ledger. Entries dated after the close are accepted as normal.

See the [ledger's guide § Accounting periods](https://github.com/joelbutcher/ledger-php/blob/main/docs/guide.md#accounting-periods) for the details.

## Correcting a mistake

Entries are never amended. Reverse the whole entry instead:

```php
$source = JournalSource::fromEvent('billing.order.placed:order-9:reversed');

$ledger->reverse($wrongEntry, $source, $now)->expect('the period is open');
```

`reverse()` posts the entry with every line's side swapped, under a source of its own (passing the original
source throws). It refuses an entry this ledger has not posted, and one that is already reversed, so the
same mistake can't be undone twice. The reversal is dated like any other entry, so a closed period refuses
it too: date it in an open one. It also names the entry it reverses, and a reversal posted from billing v0.2.0 stores that name under a
`reverses` key; reversals stored earlier read back without it. See the
[ledger's guide § Correcting a mistake](https://github.com/joelbutcher/ledger-php/blob/main/docs/guide.md#correcting-a-mistake).

## Agency

If you collect money as an agent for a principal (a supplier you resell for, say) and the share owed onward must be kept
out of your income at placement, use `AgencyChartOfAccounts` with `AgencyPostingPolicy`.

`AgencyPostingPolicy` is not a `PostingPolicy`. Its `postPlacement()` takes `AgencyComponents`
and an `AgencyChart`:

```php
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Core\Ledger\AgencyChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\AgencyComponents;
use JoelButcher\Billing\Core\Ledger\AgencyPostingPolicy;

$chart = new AgencyChartOfAccounts();
$source = JournalSource::fromEvent('billing.order.placed:order-1');

$entry = new AgencyPostingPolicy()->postPlacement($source, $placedAt, new AgencyComponents(
    principal: Provider::fromString('acme_principal'),
    owedOnward: Money::of('80.00', 'GBP'),
    fee: Money::of('15.00', 'GBP'),
    commission: Money::of('5.00', 'GBP'),
    taxes: [new TaxTotal('TAX', Money::of('20.00', 'GBP'))],
), $chart);

$ledger->recordEntry($source, $entry)->expect('the period is open');
```

| Line | Amount |
|---|---|
| `Dr accounts_receivable` | £120.00 |
| `Cr principal_creditor:acme_principal` | £80.00 |
| `Cr fee_income` | £15.00 (only when positive) |
| `Cr commission_income:acme_principal` | £5.00 (only when positive) |
| `Cr tax_liability:TAX` | £20.00 (one line per positive code) |

Keep the tax out of `owedOnward`. Folded in, it is credited to the principal, and a later reversal
carrying the tax would relieve a liability the placement never booked.

Record this entry **instead of** the `PlacementPolicy` entry, never as well. Choosing the agency
chart does not change placement on its own: under it `revenue()` is `fee_income`, so
`DefaultPlacementPolicy` would credit the whole net, the principal's share included, to `fee_income`.
Posting both would debit `accounts_receivable` twice. Every other transaction still posts through your
`PostingPolicy`, except a reversal of the placement.

Book the same components on the placement's own stream at the same time, keyed by the order. That
stream is what every later reversal is decided against. `forOrder()` prefixes the order's id with
`agency_placement:`, so the two streams can share one events table without colliding:

```php
use JoelButcher\Billing\Contracts\Ledger\AgencyPlacementId;
use JoelButcher\Billing\Infra\Ledger\AgencyPlacement;

$placements->persist(AgencyPlacement::book(
    AgencyPlacementId::forOrder($orderId),
    $components,
    $placedAt,
));
```

### Reversing a placement

A credit note, refund to balance or refund that gives back some or all of an agency placement must
take the principal's share back out of `principal_creditor`, not out of income. Decide it on the
placement's stream first, then post the split it recorded with `postReversal()`, in place of your
`PostingPolicy`'s entry:

```php
use JoelButcher\Billing\Contracts\Ledger\AgencyReversalOutcome;
use JoelButcher\Billing\Contracts\Ledger\AgencyReversalRejection;

// $creditNote is the credit_note fact CreditNoteTransactionFactory built from billing.order.netted_to_credit.
$placement = $placements->retrieve(AgencyPlacementId::forOrder($orderId));
$decided = $placement->reverse($creditNote);
$placements->persist($placement);

$decided->match(
    err: fn(AgencyReversalRejection $rejection) => $this->refuseCancellation($rejection),
    // A redelivery was posted when it was first recorded; post only a new reversal.
    ok: fn(AgencyReversalOutcome $outcome) => $outcome->isRedelivery() ? null : $ledger->recordTransaction(
        $creditNote,
        new AgencyPostingPolicy()->postReversal($creditNote, $outcome->split, $chart),
    )->unwrap(),
);
```

Giving back half of the £120.00 placement above, £60.00 carrying £10.00 of TAX:

| Line | Amount |
|---|---|
| `Dr principal_creditor:acme_principal` | £40.00 |
| `Dr fee_income` | £7.50 |
| `Dr commission_income:acme_principal` | £2.50 |
| `Dr tax_liability:TAX` | £10.00 |
| `Cr customer_balance:internal` | £60.00 |

The tax relieved is the transaction's own breakdown; the rest splits over what is left of the onward
share, fee and commission, in proportion, any penny left over going to the onward share first. Because
each reversal splits what is *left*, a run of partial reversals that adds up to the placement returns
every account to exactly where it stood. The credit side is the type's own: the customer's
balance for a `credit_note` or `refund_to_balance`, `gateway_clearing:{provider}` for a `refund`.

`reverse()` answers `Err(AgencyReversalRejection)` and records nothing when the amount net of tax,
or any code's tax, is more than earlier reversals left. A credit carrying too little tax is refused on
its net, so it cannot take the rest from the principal, and tax under a code the placement never booked
has nothing left to relieve. A transaction it has already reversed records nothing and comes back as a
redelivery (`isRedelivery()`), so your handler skips posting it and a redelivered cancellation never
gives anything back twice. The same id carrying different amounts throws: that is two facts under one
id. Persist the placement and record the ledger entry in one database transaction, since a handler that
stopped between the two would read its retry as a redelivery and never post it. It throws
`InvalidArgumentException` for a type that reverses no supply, another currency, a negative code, or no
breakdown at all when the placement was taxed, and `postReversal()` throws when handed a split decided
for another transaction.

Two cancellations of one placement handled at once collide on the placement stream's version when they
persist. That only protects you if your message repository refuses a stale version, as a unique
`(aggregate_root_id, version)` index does: retry the loser, and it decides against what the winner
recorded. Extend `Testing\Contract\AgencyPlacementStoreTestCase` with your repository to prove it
does; see [Testing](../testing.md#the-agency-placement-store).

### Paying the principal

When you pay the principal what you owe it, record a remittance. Build it with
`RemittanceTransactionFactory` and post it through your `PostingPolicy` with the agency chart:

```php
use JoelButcher\Billing\Core\Ledger\DefaultPostingPolicy;
use JoelButcher\Billing\Core\Ledger\RemittanceTransactionFactory;

$remittance = RemittanceTransactionFactory::forPrincipal(
    TransactionId::fromString($ids->ulid()),
    Provider::fromString('acme_principal'),
    Money::of('80.00', 'GBP'),
    'bank_payment_2026_11',      // the bank payment's own reference
    $paidAt,
);

$ledger->recordTransaction($remittance, new DefaultPostingPolicy()->post($remittance, $chart))
    ->unwrap();   // Err(ClosedAccountingPeriod) if it falls in a closed period
```

| Line | Amount |
|---|---|
| `Dr principal_creditor:acme_principal` | £80.00 |
| `Cr held_money_bank:default` | £80.00 |

The bank is the one your policy's `PayoutBankRouting` chooses, as for a payout, so a
`BankPerCurrency` that has no route for the remittance's currency throws `UnroutablePayout`. On the
segregated chart (below) it is the account the money's holding basis requires, so a remittance of money
held as the principal's agent leaves `principal_money_bank:{ref}`. The
principal is the factory's `$principal`, carried as the transaction's external reference, and the
payment reference makes a remittance that settles a whole period matchable to the payment that left
the bank.

A remittance is recorded as given. Paying £85 against £80 owed leaves `principal_creditor` £5 in debit,
for your reconciliation to find; nothing refuses it.

### Tax the principal settles itself

A placement books each code's tax to `tax_liability:{code}`, ready for you to pay to the authority.
Under some agency terms the principal pays that tax itself. You then owe the tax you collected to the
principal, and pay it over with its share. Which applies is part of the principal's terms, code by code,
and they can change over time, so the terms are a stream of their own, one per principal, each change
effective from an instant:

```php
use Brick\DateTime\ZonedDateTime;
use JoelButcher\Billing\Contracts\Ledger\PrincipalTermsId;

// $principalTerms is your PrincipalTermsRepository. A stream nobody has written to is a
// principal with no elections, so there is nothing to create first.
$terms = $principalTerms->retrieve(PrincipalTermsId::forPrincipal(Provider::fromString('acme')));
$terms->electTaxPassThrough('TAX', ZonedDateTime::parse('2027-01-01T00:00Z')->getInstant());   // acme settles TAX from then
$principalTerms->persist($terms);

// When the terms change, the agent settles it again from a later date:
$terms->revokeTaxPassThrough('TAX', ZonedDateTime::parse('2028-01-01T00:00Z')->getInstant());
```

Record a change before it takes effect, at the latest by the first placement it should cover. A
placement keeps the routing it was booked with, so a change dated before placements already booked does
not re-route them: those keep posting, and reversing, to the account they were booked to. Effective-from
values are instants, so convert a start date agreed in local time: 1 January begins at
`2027-01-01T00:00Z` in UTC, but the evening before in a timezone ahead of UTC.

`taxSettlementAt($code, $at)` answers who settled a code at an instant: the latest change effective at or
before it, or the agent when there is none. Each code's changes must run forward in time and alternate,
so there is always exactly one answer; an election while one already stands, a revocation with none, or
a change dated before the code's latest throws `DomainException`. The same change delivered again
records nothing.

A change scheduled for the future can be withdrawn by recording the opposite change at the same instant,
but only if you pass the instant you decide it at as `$asOf`. The core reads no clock, so that instant is
yours, from your PSR-20 clock:

```php
// Withdraw an election before it takes effect.
$terms->revokeTaxPassThrough(
    'TAX',
    ZonedDateTime::parse('2027-01-01T00:00Z')->getInstant(),   // the election's own instant
    Instants::now($clock),                                     // when you decide it: before that instant
);
```

Passed that way, the revocation replaces the election, so nothing is routed to acme from it. It is
accepted only while `$asOf` is strictly before the election's instant, since a change is in force from its
own instant (`it can no longer be replaced`). Without `$asOf`, a change at the latest change's instant is
refused (`must come after it`), and the only way to end the election is from a later instant, which leaves
it in force until then. The withdrawal is recorded as an ordinary `billing.principal_terms.tax_pass_through_revoked`
at the election's instant, so two changes then share it, and the one recorded later answers; a projection
of your own must break that tie the same way. A scheduled revocation is withdrawn the same way, by electing
at its instant.

With `$asOf`, a change dated before it is refused as backdated (`would be backdated`): placements already
booked keep their routing, so a change that names a past instant would not reach them. Record changes
before they take effect. Without `$asOf` a past date is accepted, and placements already booked still keep
their routing.

A redelivered change records nothing. The ledger tells a redelivery from a reinstatement by whether the
identical change it repeats still stands: a change replaced at its own instant no longer does, so electing
again at a withdrawn election's instant is refused (`it cannot be reinstated there`) rather than read as a
redelivery. Elect from another instant instead.

When you book a placement, settle its components under the terms at the placement's instant, then post
and book them exactly as before:

```php
$components = $components->settledUnder($terms, $placedAt);

$ledger->recordEntry($source, new AgencyPostingPolicy()->postPlacement($source, $placedAt, $components, $chart))
    ->expect('the period is open');
$placements->persist(AgencyPlacement::book($placementId, $components, $placedAt));
```

For a £9.20 placement for a principal that settles TAX itself:

| Line | Amount |
|---|---|
| `Dr accounts_receivable` | £9.20 |
| `Cr principal_creditor:acme` | £6.60 |
| `Cr commission_income:acme` | £1.70 |
| `Cr principal_tax_creditor:acme` | £0.90 |

`principal_tax_creditor:{principal}` is kept apart from `principal_creditor:{principal}`, so the share
and the tax reconcile separately. With no election, or with components you did not settle under any
terms, every code goes to `tax_liability:{code}` exactly as before.

The placement records the routing it booked (`billing.agency_placement.booked` stores `tax_settlements`
when a code goes to the principal), and every reversal relieves the account the placement booked, never
what the terms say at the time of the reversal. A placement booked before an election and reversed after
it relieves `tax_liability:{code}`; one booked under an election and reversed after it ends relieves
`principal_tax_creditor:{principal}`. The amounts split exactly as for any other reversal.

To pay the principal, record one bank payment as two facts with the same payment reference: the share
as a `principal_remittance`, the tax as a `principal_tax_remittance`. `forPayment()` splits the payment for you:

```php
$facts = RemittanceTransactionFactory::forPayment(
    TransactionId::fromString('PAY-0001:share'),
    TransactionId::fromString('PAY-0001:tax'),
    $acme,
    Money::of('7.50', 'GBP'),   // what left the bank
    Money::of('0.90', 'GBP'),   // the tax in it: what principal_tax_creditor:acme holds
    'PAY-0001',
    $paidAt,
);

foreach ($facts as $remittance) {
    $ledger->recordTransaction($remittance, new DefaultPostingPolicy()->post($remittance, $chart))->unwrap();
}
```

The share is the payment less the tax. A half that comes to zero is left out, so a payment with no tax
is a `principal_remittance` alone. The tax is one amount, since the principal's tax account is one account whatever
the code: sum the codes you owe first. `forPrincipal()` and `forPassedThroughTax()` build either half on
its own.

| Line | Amount |
|---|---|
| `Dr principal_creditor:acme` | £6.60 |
| `Cr held_money_bank:default` | £6.60 |
| `Dr principal_tax_creditor:acme` | £0.90 |
| `Cr held_money_bank:default` | £0.90 |

Each has its own external reference, `acme/principal_remittance/PAY-0001` for the share and
`acme/principal_tax_remittance/PAY-0001` for the tax, because reconciliation matches one fact per external
reference. Both carry `PAY-0001` as their provenance reference, so your bank reconciliation groups them by
provenance and sums them to the £7.50 that left the bank. Each is recorded as given: overpaid tax shows as a debit on
`principal_tax_creditor`, apart from the share.

### Keeping money apart by the basis it is held on

A business may hold money for its customers, hold money as a principal's agent, and hold its
own money, and is often required to keep them apart. `SegregatedAgencyChartOfAccounts` gives each a kind of
bank account. It takes a `HoldingBasisRouting` that says which basis each transaction's money is held
on, so a segregated chart without one cannot be built:

| `HoldingBasis` | Bank account |
|---|---|
| `Customers` | `customer_money_bank:{ref}` |
| `Principal` | `principal_money_bank:{ref}` |
| `Own` | `operating_bank:{ref}` |

`Customers` is money held for customers that stays theirs until it is due elsewhere. `Principal` is
money collected as a principal's agent on terms under which it is the principal's once collected. `Own`
is the business's own money, in its operating account. Which applies is a question for your own terms.

The `{ref}` still comes from your `PayoutBankRouting`, so `BankPerCurrency` gives you `customer_money_bank:gbp`
and `customer_money_bank:eur`. Every bank leg resolves through the basis: a `Payout`, a `PayoutReversal` and a
`PrincipalRemittance` all land in the account their money's basis requires. Use `SingleBasis` when you hold all
of it one way, and `BasisPerProvider` when the basis differs by counterparty and each counterparty's
money arrives and leaves on its own basis.

Route a sum to one basis for its whole life. If a gateway's payouts are routed to `Customers` and the
remittance of the same money to `Principal`, the remittance credits `principal_money_bank` with
money that only ever reached `customer_money_bank`. The core has no type that moves money between the customer-money
and principal-money accounts, so a business that holds customers' money for them and then owes part of
it to a principal as agent cannot yet record that move.

#### Gateway fees taken from held money

A gateway keeps its fee out of the payout, so the customer-money or principal-money account receives less than
you owe the people whose money it is. You make the difference good from your own money, and take back a
fee the gateway later hands back, for example when it returns its processing fee on a refund.
`FeeFundingPolicy::dueFor()` says which transfer each recorded fee leaves due:

| Recorded transaction | Due |
|---|---|
| `fee`, `dispute_fee` | `transfer_from_operating` of the same amount |
| `fee_reversal` | `transfer_to_operating` of the same amount |
| a fee on money routed to `Own`, or any other type | nothing |

The money has to move at your bank before the ledger records it, so the policy returns an
`OperatingTransferDue` rather than a transaction. Pay it, then record `confirmed()` with the bank
transfer's reference. Its id is derived from the fee, so asking twice gives the same id: key your
payments on it and skip one already made. Recording the same id twice throws `LogicException`, but by
then the money has moved twice, so it is a backstop, not idempotency. Several dues may share one bank
transfer; record each with that reference.

Settlement records `fee` and `fee_reversal`. A `dispute_fee` comes from your payments flow, when a
dispute is opened, so ask `dueFor()` wherever you record that transaction too.

```php
use JoelButcher\Billing\Contracts\Ledger\HoldingBasis;
use JoelButcher\Billing\Core\Ledger\DefaultPostingPolicy;
use JoelButcher\Billing\Core\Ledger\FeeFundingPolicy;
use JoelButcher\Billing\Core\Ledger\OperatingTransferDue;
use JoelButcher\Billing\Core\Ledger\SegregatedAgencyChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\SingleBank;
use JoelButcher\Billing\Core\Ledger\SingleBasis;

$chart = new SegregatedAgencyChartOfAccounts(new SingleBasis(HoldingBasis::Customers));
$policy = new DefaultPostingPolicy(new SingleBank('gbp'));

foreach ($settlement->recordedTransactions() as $recorded) {
    $ledger->recordTransaction($recorded, $policy->post($recorded, $chart))->unwrap();

    FeeFundingPolicy::dueFor($recorded, $chart)->inspect(
        fn(OperatingTransferDue $due) => $transfers->queue($due),   // yours: pays it, keyed on $due->id
    );
}

// Later, once your bank confirms the transfer:
$funding = $due->confirmed($bankTransferReference, $transferredAt);
$ledger->recordTransaction($funding, $policy->post($funding, $chart))->unwrap();
```

A £0.35 fee on money held for customers posts:

| Line | Amount |
|---|---|
| `Dr customer_money_bank:gbp` | £0.35 |
| `Cr operating_bank:gbp` | £0.35 |

The transfer's counterparty is the fee's gateway. The policy throws `UnroutablePayout` if the chart's
routing would post the transfer on a different basis from the fee, before any money moves. Your
`PayoutBankRouting` must also give the transfer the same bank reference as that gateway's payouts;
`SingleBank` and `BankPerCurrency` do. An unmatched settlement line records no fee, so nothing is due for it
until you resolve the discrepancy. Whether a counterparty bears gateway fees is
your agreement; fund only the fees you bear.

#### Transfers you make yourself

`OperatingTransferTransactionFactory` builds a transfer you decide on. `fromOperating()` pays your own money
into the held account; `toOperating()` runs the other way, for commission once it is due: it debits
`operating_bank:gbp` and credits the held account. The transfer's counterparty is what a
`BasisPerProvider` routes on, so name the counterparty whose money the transfer draws on. Record a
transfer once the bank confirms it.

A transaction whose counterparty `BasisPerProvider` has no route for throws `UnroutablePayout`, as does
a transfer of money routed to `Own`. A transfer on any other chart throws
`UnsupportedTransactionType`.

To take payments through two accounts at one gateway, one for money held for customers and one for money held as
an agent, give each account its own provider name and route each to its basis:

```php
use JoelButcher\Billing\Core\Ledger\BasisPerProvider;

$chart = new SegregatedAgencyChartOfAccounts(
    new BasisPerProvider()
        ->route('acme_customers', HoldingBasis::Customers)
        ->route('acme_principal', HoldingBasis::Principal)
        ->route('acme', HoldingBasis::Principal),   // the principal, for its remittances
);
```

Each provider name then has its own gateway adapter, clearing and fee accounts and settlement reports.
The name is stored on every transaction, so choose it once.

> **The core records and enforces what you configure.** No regime's segregation, calculation,
> reconciliation or timing rules are built in, and whether an arrangement satisfies your regulator is
> your call. The charts book what is owed to the principal at placement, keep money apart by basis,
> and record the transfers you make. Nothing more:
>
> - `AgencyChartOfAccounts` has one kind of bank account, `held_money_bank:{ref}`, which says the
>   money is held for others but not on which basis. Use the segregated chart to keep money held as a
>   principal's agent apart from money held for customers.
> - There is no calculation of what must be held and no reconciliation of held money, and nothing
>   refuses a transfer your rules forbid: commission withdrawn before it is due, a customer's money paid out beyond their
>   balance, or money left too long in the wrong account.
> - Nothing settles `tax_liability:{code}` yet: there is no transaction type for paying the tax you
>   collected to the authority. Tax a principal settles itself goes to the principal instead, and a
>   `principal_tax_remittance` settles it.
> - The onward share is reversed only when you post the reversal with `postReversal()`, from the split
>   the placement's stream decided. Posted through
>   `DefaultPostingPolicy`, a `Refund`, `RefundToBalance` or credit note posts its gross against
>   contra-income and never reduces `principal_creditor`, and a `Chargeback` always does.
>
> See the README's [Money held for others](../../README.md#money-held-for-others) section.

## Who posts what

Nothing in the core posts to the ledger by itself. These are the handlers you write, and the shipped
pieces each one uses:

| React to | Build the posting with | Then call |
|---|---|---|
| `billing.order.placed` | your `PlacementPolicy` (or `AgencyPostingPolicy`) | `recordEntry()`, if it returned an entry |
| `billing.order.netted_to_credit` | `CreditNoteTransactionFactory::forNettedCredit()` | `recordTransaction()` |
| `billing.payment.captured` | `PaymentTransactionFactory::fromCaptured()` (`charge`) | `recordTransaction()` |
| `billing.payment.confirmed` (direct debit) | `PaymentTransactionFactory::fromConfirmed()` (`charge`) | `recordTransaction()` |
| `billing.payment.disputed` | `PaymentTransactionFactory::fromDisputed()` (`chargeback`) | `recordTransaction()` |
| `billing.payment.dispute_fee_charged` | `PaymentTransactionFactory::fromDisputeFeeCharged()` (`dispute_fee`) | `recordTransaction()` |
| `billing.refund.succeeded` | `Refund::producedTransaction()`, built by `RefundTransactionFactory` (`refund` or `refund_to_balance`) | `recordTransaction()` |
| `billing.lender_advance.funded`, `.commission_recorded`, `.commission_clawback_recorded`, `.clawback_recorded`, `.refunded_to_lender` | `LenderAdvance::producedTransactions()`, built by `LenderAdvanceTransactionFactory` | `recordTransaction()` |
| `billing.lender_advance.ended_early` | `LenderAdvance::producedTransactions()`, built by `LenderAdvanceTransactionFactory`: both a `refund_to_lender` for the undone part and an `advance_clawback` for the part owed again, each only when it is not zero | `recordTransaction()`, once for each |
| a lender's transfer reaching your bank, or you paying a lender | `LenderSettlementTransactionFactory::forSettlement()` (`lender_settlement`) or `forPayment()` (`lender_payment`); `LenderStatementNet::of()` chooses between them by the sign of a statement's net you book by hand (`manual` provenance) | `recordTransaction()` |
| `billing.lender_statement.net_recorded` | the event's `transaction` property (or `LenderStatement::recordedTransaction()`), which the aggregate built with `LenderStatementNet::fromStatement()` (`lender_statement` provenance, the statement's id as its reference). Don't build it a second time | `recordTransaction()` |
| `billing.settlement.fee_recorded`, `billing.settlement.payout_recorded` | the event's `transaction` property (or `Settlement::recordedTransactions()`) | `recordTransaction()` |
| `billing.balance.credited` | a `Transaction` typed by `CreditSource::toLedgerTransactionType()` | `recordTransaction()` |
| `billing.balance.applied_to_order` | a `BalanceDebit` transaction | `recordTransaction()` |

In each case the entry comes from your posting policy: `$policies->post($transaction, $chart)`.

## Events

| Event name | Class | Recorded when |
|---|---|---|
| `billing.ledger.account_opened` | `AccountOpened` | an entry first uses an account |
| `billing.ledger.transaction_recorded` | `TransactionRecorded` | `recordTransaction()` succeeds |
| `billing.ledger.journal_entry_posted` | `JournalEntryPosted` | `recordTransaction()` or `recordEntry()` succeeds |
| `billing.ledger.accounting_period_closed` | `AccountingPeriodClosed` | `closePeriod()` |

The event classes come from the ledger package, in `JoelButcher\Ledger\Core\Events`. The ledger names
them under the prefix billing gives it, `BillingClassNames::PREFIX`, so they keep the names billing has
always stored. `BillingClassNames::inflector()` already includes them.

## What it refuses

`InvariantViolationException` is `Psl\Exception\InvariantViolationException`, the ledger's way of saying
your code passed something it should not. It is a `RuntimeException`, so if you retry on those, leave this
one out: the same call fails the same way every time.

| Case | Outcome |
|---|---|
| An entry dated before a closed period's end | `Err(ClosedAccountingPeriod)`, nothing recorded |
| Lines that do not balance per currency, or no lines | `UnbalancedJournalEntry` from `JournalEntry::of()` |
| A zero or negative transaction | `InvalidArgumentException` from `Transaction` |
| A zero or negative journal line | `InvariantViolationException` from `JournalLine` |
| Taxes on a type that does not reverse a supply, or tax larger than the amount | `InvalidArgumentException` from `Transaction` |
| A second entry for a source already in the stored books | `SourceAlreadyPosted`, a `LogicException` that carries the source |
| An entry whose source already posted different money | `SourcePostedDifferently`, a `LogicException` |
| A source recorded twice on one ledger object, without loading it again | `LedgerNotReloaded`, a `LogicException` |
| `reverse()` of an entry that is not posted, already reversed, or partly corrected | `EntryNotPosted`, `EntryAlreadyReversed` or `EntryPartlyCorrected`, each a `LogicException` |
| A transaction whose entry does not match it (other source, time, currency or amount) | `InvariantViolationException` |
| A transaction-backed source passed to `recordEntry()` | `InvariantViolationException`: use `recordTransaction()` |
| An account code seen again with a different `AccountType` | `InvariantViolationException` |
| A transaction type that is not registered, or one of the four retired types (see [transaction types](../reference/transaction-types.md#retired-wire-names)) | `JoelButcher\Ledger\Contracts\UnsupportedTransactionType` |
| A `PrincipalRemittance` or `PrincipalTaxRemittance` on a chart with no principal account | `UnsupportedTransactionType`, billing's subclass of the ledger's |
| Text that is not valid UTF-8 | `InvariantViolationException` from the ledger |
| An entry with an amount that would not read back at its currency's standard scale | `InvariantViolationException` from the ledger |
| A principal-terms change that is out of order, or leaves a code settled as it already is | `DomainException` |
| A payout or remittance in a currency your `BankPerCurrency` does not route | `UnroutablePayout` |
| A period close that does not move forward | `InvariantViolationException` |
