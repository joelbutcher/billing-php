# Lender finance

Point-of-sale finance looks like one product, but it is two things. A lender agrees credit with your
customer, under terms that belong to the two of them; and money moves between the lender and you
because of it. The core treats them differently:

- **The credit agreement is yours and the lender's.** Eligibility, the offer, the signature, a
  cooling-off period, recourse, arrears, default, instalments and the APR are commercial terms. The
  core models none of them.
- **The money is the core's.** The lender pays you an advance for one or more orders, pays you
  commission, takes some of either back, and settles what it owes into your bank. The core records
  each of those facts, checks that they add up, pays the orders through ordinary allocation and posts
  the ledger.

So the core owns no credit product. It keeps one thin record per advance, the **lender advance**, with
no lifecycle: every fact on it is a sum the lender states, and the advance refuses any sum its running
totals cannot hold. Your application decides what happened under the agreement and turns each decision
into at most one call on the core. This guide shows one way to compose that.

**The interface and handlers in this guide are illustrative.** They are not part of the package and
no test runs them. Copy them into your own code and adapt them; nothing in `src/` depends on them.
Worked scenarios for the core's side are in
[`features/lender_advances.feature`](../../features/lender_advances.feature) and the lender scenarios in
[`features/process.feature`](../../features/process.feature) (plain-English scenarios, written in Gherkin
and run by the test suite with Behat).

- [What the core keeps](#what-the-core-keeps)
- [Recording an advance](#recording-an-advance)
- [Keep the policy apart from the money](#keep-the-policy-apart-from-the-money)
- [Mapping lender events onto the core](#mapping-lender-events-onto-the-core)
- [Choosing a clawback or a refund to the lender](#choosing-a-clawback-or-a-refund-to-the-lender)
- [Deposits, several orders and overpayment](#deposits-several-orders-and-overpayment)
- [Settlement](#settlement)
- [Taking in a lender's statement](#taking-in-a-lenders-statement)
- [Agents introducing a lender](#agents-introducing-a-lender)
- [What it refuses](#what-it-refuses)
- [Who owns what](#who-owns-what)

---

## What the core keeps

One `LenderAdvance` per advance, under a `LenderAdvanceId` you choose. Each money fact on
it has a command under `JoelButcher\Billing\Core\Financing\Command`, a method on the advance, an
event and a ledger transaction:

| Money fact | Command | Method | Event | Transaction type |
|---|---|---|---|---|
| The lender pays for one or more orders | `FundLenderAdvance` | `LenderAdvance::fund()` | `billing.lender_advance.funded` | `lender_advance` |
| The lender pays you commission | `RecordLenderCommission` | `recordCommission()` | `billing.lender_advance.commission_recorded` | `commission` |
| The lender takes commission back | `RecordCommissionClawback` | `recordCommissionClawback()` | `billing.lender_advance.commission_clawback_recorded` | `commission_clawback` |
| Part of the advance goes back to the lender and the sale stands | `RecordAdvanceClawback` | `recordClawback()` | `billing.lender_advance.clawback_recorded` | `advance_clawback` |
| The sale is undone and the money goes back to the lender | `RefundAdvanceToLender` | `refundToLender()` | `billing.lender_advance.refunded_to_lender` | `refund_to_lender` |
| The lender ends the agreement early and takes back one figure, part undoing the sale and part owed again | `EndLenderAdvanceEarly` | `endEarly()` | `billing.lender_advance.ended_early` | `refund_to_lender` for the undone part and `advance_clawback` for the part owed again, each only when it is not zero |

The lender paying into your bank is not a fact on any one advance: a lender settles many advances in
one transfer. Record it with `LenderSettlementTransactionFactory::forSettlement()`, which builds a
`lender_settlement` (see [Settlement](#settlement)).

There is no proposal, approval, signature, cooling-off, recourse, arrears or default in the core. Each
of those is a decision you make with the lender, and where a decision moves money it ends in one of
the calls above.

## Recording an advance

The lender tells you it has paid. Open the advance with the orders it pays for, in the priority it
should pay them, and the lender's own reference:

```php
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Financing\Command\FundLenderAdvance;
use JoelButcher\Billing\Infra\Financing\LenderAdvance;
use JoelButcher\Ledger\Contracts\TransactionId;
use Psl\Collection\Vector;

$lender = Provider::fromString('acme_lender');

$advance = LenderAdvance::fund(new FundLenderAdvance(
    advanceId: LenderAdvanceId::fromString('adv_' . $ids->ulid()),
    lender: $lender,
    orderIds: new Vector([OrderId::fromString('order-1')]),
    amount: Money::of('900.00', 'GBP'),
    advance: new ExternalRef($lender, 'advance', 'ADV-20817'),   // the lender's reference
    transactionId: TransactionId::fromString('txn_' . $ids->ulid()),
    fundedAt: $paidAt,
));

$advances->persist($advance);   // your LenderAdvanceRepository
```

The aggregate shares its short name with the ledger transaction type
`Contracts\Ledger\TransactionTypes\LenderAdvance`. Where one file needs both, alias the transaction
type: `use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\LenderAdvance as LenderAdvanceTransaction;`.

Persist it under the correlation id of the orders' workflow, as you would a payment for those orders,
so the sagas see the advance and the orders as one workflow (see [Integration](../integration.md)).

Three things then happen, none of which you call:

- **`LenderAdvanceProcess` pays the orders.** It asks your `ObligationTargetResolver` what each order
  still owes and commands one `AllocateFunding` per order with the `lender_advance` funding source,
  keyed on the advance, so each order is paid through ordinary allocation like a captured payment.
- **`OrderSettlementProcess` stops collecting.** When `billing.lender_advance.funded` names an order, its
  settlement process waits for Allocation instead of chasing the customer.
- **The ledger fact is ready.** `producedTransactions()` returns the advance's `lender_advance`
  transaction: `Dr lender_clearing:{lender} / Cr accounts_receivable`. Post it with
  `recordTransaction()` as in the [Ledger guide](ledger.md#money-from-and-back-to-a-lender).

Every later fact is a call on the retrieved advance:

```php
$advance = $advances->retrieve($advanceId);

$advance->recordCommission(
    TransactionId::fromString('txn_' . $ids->ulid()),
    Money::of('45.00', 'GBP'),
    new ExternalRef($lender, 'commission', 'COM-20817'),
    $recordedAt,
);

$advances->persist($advance);
```

Each method yields one transaction, and `producedTransactions()` returns them in the order recorded.
Post only the ones you have not posted yet.

## Keep the policy apart from the money

Your agreement workflow is policy: it knows the lender's states, timers and terms, and decides what
each lender event means for you. The core is money movement: it records an amount and refuses one that
does not add up, and decides nothing about entitlement. Keep them apart, so that every lender event
passes through your policy first and ends in at most one core call.

One way to write that boundary is an interface of your own that answers each lender event with the
core command it leads to, or with nothing:

```php
use JoelButcher\Billing\Contracts\Process\AddressedCommand;

/**
 * Illustrative, consumer-side. Your agreement's own states and timers live behind it:
 * the signature deadline, the cooling-off window, the recourse terms. Each method
 * answers a lender event with the core command it leads to, or null when the event
 * moves no money. LenderEvent and Recourse are your own types.
 */
interface CreditAgreementWorkflow
{
    /** The customer asked for finance: pause collection while the lender decides. */
    public function onProposed(LenderEvent $event): ?AddressedCommand;      // SuspendSettlement

    /** The lender said no, or the offer lapsed: collect from the customer again. */
    public function onDeclined(LenderEvent $event): ?AddressedCommand;      // ResumeSettlement

    public function onFunded(LenderEvent $event): AddressedCommand;         // FundLenderAdvance

    public function onCommission(LenderEvent $event): AddressedCommand;     // RecordLenderCommission

    /** Inside your cooling-off window, or a cancellation you treat as undoing the sale. */
    public function onWithdrawal(LenderEvent $event): ?AddressedCommand;    // RefundAdvanceToLender

    /**
     * Your recourse terms decide whether the lender may pass the loss back. A default is an early
     * ending with `EndingReason::defaulted()`: the lender takes back its figure, the
     * undone part is refunded, and the rest is owed again. Whether to waive that rest is your
     * decision, made after the ending is reported (see below).
     */
    public function onDefault(LenderEvent $event, Recourse $terms): ?AddressedCommand; // EndLenderAdvanceEarly

    public function onEarlySettlement(LenderEvent $event): ?AddressedCommand; // RecordCommissionClawback
}
```

Each answer is an `AddressedCommand`: `SuspendSettlement` and `ResumeSettlement` (from
`JoelButcher\Billing\Core\Ordering\Command`) addressed to the order, the lender-advance commands
addressed to the advance. Your command handler retrieves the aggregate, calls the method the command
names, and persists it, as for any webhook (see
[Translating webhooks](../integration.md#translating-webhooks)). For example, a withdrawal inside your
cooling-off window:

```php
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Core\Financing\Command\RefundAdvanceToLender;
use JoelButcher\Ledger\Contracts\TransactionId;

public function onWithdrawal(LenderEvent $event): ?AddressedCommand
{
    $agreement = $this->agreements->forLenderReference($event->agreementRef);   // yours

    if (!$agreement->coolingOff->contains($event->occurredAt)) {
        return null;   // outside the window: your terms say what happens instead
    }

    return AddressedCommand::of($agreement->advanceId, new RefundAdvanceToLender(
        advanceId: $agreement->advanceId,
        transactionId: TransactionId::fromString('txn_' . $this->ids->ulid()),
        gross: $event->amount,                                                 // the lender's figure
        taxes: [new TaxTotal('VAT', $agreement->vatInside($event->amount))],  // yours to state
        refund: new ExternalRef($agreement->lender, 'refund_to_lender', $event->reference),
        refundedAt: $event->occurredAt,
    ));
}
```

Claim the lender's event id before anything acts on it, as for any webhook. The advance also
recognises a lender fact it has already recorded, by its reference:

- **An exact repeat records nothing.** The same reference, for the same kind of fact and the same
  amount, is the same fact arriving again, even under a new transaction id. The call returns and no
  event is recorded.
- **A reused reference is refused.** The same reference for another kind of fact, or for another
  amount (an amount in another currency included), is a different fact claiming a used reference.
- **Tax is not compared.** A refund to the lender repeated with another tax breakdown, but the same
  reference and gross, counts as a repeat.
- **Another lender's reference is refused first.** A reference naming another lender is refused
  before the advance looks for a repeat, so a misrouted fact is never taken for one.

A replay of `fund()` itself is guarded only by the stream. `fund()` starts a new advance, so it has no
earlier facts to compare against, and under a new `LenderAdvanceId` a redelivered funding is a second
advance. Derive the `LenderAdvanceId` from the lender's advance reference, so a redelivered funding names
the stream that already exists, and have your event store refuse a second start of one stream.

## Mapping lender events onto the core

One row per lender event. "Allocation effect" is what happens to the orders the advance pays for.

| Lender event | Your decision | Core call | Transaction type | Allocation effect |
|---|---|---|---|---|
| Finance proposed | Pause collection while the lender decides | `suspendSettlement()` on each order (`SuspendSettlement`) | none | None; the order's payment deadline is stood down |
| Declined, or the offer lapsed unsigned | Collect from the customer again | `resumeSettlement()` on each order (`ResumeSettlement`) | none | None; the deadline is re-armed from the resume |
| Approved, signed, activated | Nothing moves yet | none | none | None |
| Funded | Record what the lender paid | `LenderAdvance::fund()` (`FundLenderAdvance`) | `lender_advance` | `LenderAdvanceProcess` allocates it across the orders |
| Commission stated | Record the lender's figure | `recordCommission()` (`RecordLenderCommission`) | `commission` | None |
| Withdrawal after funding, inside cooling-off | The sale is undone | `refundToLender()` (`RefundAdvanceToLender`), with the tax inside | `refund_to_lender` | `LenderAdvanceReturnProcess` reverses that much of the advance's allocation |
| Cancellation that undoes the sale | The sale is undone | `refundToLender()` (`RefundAdvanceToLender`) | `refund_to_lender` | Reversed, as above |
| Cancellation where part of the advance goes back and the sale stands | Record the lender's figure | `recordClawback()` (`RecordAdvanceClawback`) | `advance_clawback` | Reversed, as above |
| Default, with recourse | The lender takes back its figure | `endEarly()` (`EndLenderAdvanceEarly`) with `EndingReason::defaulted()` | `refund_to_lender` for the undone part and `advance_clawback` for the part owed again | Reversed for the lender's whole figure |
| Default, without recourse | The lender absorbs it | none | none | None; the order stays paid |
| Arrears | The lender's to collect | none | none | None |
| Early settlement | The lender takes commission back | `recordCommissionClawback()` (`RecordCommissionClawback`) | `commission_clawback` | None; the order stays paid |
| Lender statement and payout | Record the money that reached your bank, or that you paid the lender | `LenderStatement::ingest()` reconciles the lines and books the net; by hand, `LenderSettlementTransactionFactory::forSettlement()` or `forPayment()`, which `LenderStatementNet` chooses between by the net's sign | `lender_settlement` or `lender_payment` | None |

Once a return's reversals have landed, `LenderAdvanceReturnProcess` raises `LenderAdvanceReturned`,
naming the orders that are no longer paid for by that much. Its `kind` says what that means for them:

- `AdvanceReturnKind::Clawback`: the sale stands and the customer still owes what the lender took back.
  Recompute the orders' paid state, and decide whether to ask the customer for another way to pay or to
  cancel what the order was for.
- `AdvanceReturnKind::RefundToLender`: the sale was undone. Add what each order gave back to its
  refunded total, as for a settled refund, so an order paid by a deposit and an advance becomes
  `refunded` once both are given back. See [Ordering](ordering.md#refunded-state).

Its `shortfall()` is any part of the return the advance no longer had allocated.

An early ending raises `LenderAdvanceEndingReturned` instead, because one figure means both things at
once. Add its `undone` to the orders' refunded totals, as for a refund to the lender, and treat its
`owedAgain` as after a clawback. Its `reason` is the `EndingReason` you gave `endEarly()`:
`cancelled`, `settled_early`, `defaulted`, or a lower_snake_case reason of your own. The core never acts
on it.

A default is an early ending with `EndingReason::defaulted()`. The lender takes back its figure. Part of
the sale is undone, and that part is refunded as `refund_to_lender`. The rest is owed again, as
`advance_clawback`. A plain `RefundAdvanceToLender` is the case where the figures match and nothing is
owed again.

The core does not mark the order refunded for the undone part. You do that, with `MarkPartiallyRefunded`
(or `MarkRefunded`), when you act on the `LenderAdvanceEndingReturned` notification.

What is owed again is yours to collect or to waive. The core never waives it. If you choose to, record a
`ShortfallWaiver` as described in [Waiving what an order owes](allocation.md#waiving-what-an-order-owes),
under a reference of your own. Allocation keeps showing the refunded part as remaining, because an
obligation never shrinks when a sale is undone. So what is owed is the allocation's remaining less the
order's refunded total, the running total you keep with the ending's `undone` added to it, and waiving
what is owed again leaves the refunded part as the remaining. Bound a waiver by what is actually owed,
the ending's `owedAgain` or the allocation's remaining less the refunded total: Allocation caps a waiver
only at its `remaining()`, which still includes the refunded part.

`EndLenderAdvanceEarly` carries all three of the lender's figures (`taken`, `undone`, `owedAgain`) and
refuses parts that do not add up when you make it. `endEarly()` takes only `taken` and `undone`, so the
parts cannot disagree inside the advance, and it caps `taken` as a whole at what is left of the
advance. It takes two transaction ids; the refund one identifies the ending to the return saga even
when nothing is undone. Both transactions of an ending carry the same `ExternalRef`, the ending's
reference, so don't key your ledger's idempotency on the external reference alone: key it on the
transaction id.

A resume never prompts the customer. Whether they need another way to pay after a decline is your
decision, so raise it yourself if you want one.

## Choosing a clawback or a refund to the lender

Both give money back to the lender out of one advance, and both reverse that much of its allocation.
They differ in what they say about the sale, and so in the tax:

| Type | Use it when | Posting | Tax relieved |
|---|---|---|---|
| `refund_to_lender` | The sale itself is undone: a withdrawal, a cancellation, a cancellation refund | `Dr refunds` (and `Dr tax_liability:{code}`) / `Cr lender_clearing:{lender}` | The tax you state, per code |
| `advance_clawback` | The sale stands and part of the advance goes back, such as a default under recourse or a cancellation that leaves the sale in place | `Dr clawbacks` / `Cr lender_clearing:{lender}` | None |

**Only `refund_to_lender` relieves any tax.** It reverses a supply, so give it the tax inside the gross,
one `TaxTotal` per code, and the posting relieves exactly that. The core never works the tax out. A
clawback recorded for a sale that was actually undone would leave that sale's tax in `tax_liability`.

If your books carry such a return somewhere other than `clawbacks`, against revenue for example, keep
recording it as a clawback and override the clawback's posting policy (see
[Extending](../extending.md#overriding-one-transaction-type)). A
[transaction type of your own](../extending.md#adding-your-own-transaction-types) posted straight to the
ledger records the money too, but no advance counts it towards its cap and no saga reverses an
allocation for it.

A commission clawback is none of these. It gives back commission, not the advance, and moves no
allocation.

When a return leaves the customer owing a remainder that the business chooses not to collect, record that
as a waiver rather than a write-off. See [Waiving what an order owes](allocation.md#waiving-what-an-order-owes).

## Deposits, several orders and overpayment

Allocation does all of this, exactly as for any other money:

- **A deposit plus an advance.** The customer pays the deposit as an ordinary `Payment`, and the advance
  pays the rest. Both allocate to the same order, in whichever order they arrive, and the order is paid
  once together they cover it.
- **Several orders.** List them in `FundLenderAdvance`'s `orderIds` in the priority the advance should
  pay them. `LenderAdvanceProcess` offers each order what it still owes, in that order, and the last
  takes whatever remains. An advance is split, never counted twice, and it cannot name one order twice.
- **Overpayment.** More than the orders owe lands on the last order, where Allocation caps it and records
  `billing.allocation.overpayment_detected`. Refund it or credit it to the customer's balance, as for any
  overpayment (see [Allocation](allocation.md)).
- **Returns.** A return reverses only what the advance itself allocated, in the same order priority, so
  it never reverses the customer's deposit.

## Settlement

A lender pays what it owes into your bank in batches, usually several advances at once, net of what it
takes back. Record one `lender_settlement` per receipt, for the amount that arrived:

```php
use JoelButcher\Billing\Core\Ledger\LenderSettlementTransactionFactory;

$settlement = LenderSettlementTransactionFactory::forSettlement(
    TransactionId::fromString('txn_' . $ids->ulid()),
    Provider::fromString('acme_lender'),
    Money::of('855.00', 'GBP'),
    'STMT-2026-11',        // the lender's reference for the transfer
    $receivedAt,
);

$ledger->recordTransaction($settlement, $policies->post($settlement, $chart))->expect('the period is open');
```

It posts `Dr bank:{bank} / Cr lender_clearing:{lender}`, the bank chosen by your `PayoutBankRouting`.
The core does not match a settlement to the advances it covers, so `lender_clearing:{lender}` shows
what the lender still owes you overall. It goes negative when you owe the lender more than it owes you,
in the same way `gateway_clearing` does after a refund. A settlement is not matched to the advances it
covers; to reconcile the lender's statement line by line, see
[Taking in a lender's statement](#taking-in-a-lenders-statement).

A negative `lender_clearing:{lender}` is cleared with `LenderSettlementTransactionFactory::forPayment()`,
which builds a `lender_payment`: the same arguments, the amount positive, posting
`Dr lender_clearing:{lender} / Cr bank:{bank}`. When a statement's net can run either way and you book it
by hand, give it to `LenderStatementNet::of()`. A positive net becomes a `lender_settlement`, a negative net
a `lender_payment` for the figure unsigned, and a net of exactly zero records nothing: `transaction()` is
none and `nettedToZero()` is true. `of()` takes the figure as given and books it with a `manual`
provenance. To have the core check the statement line by line first, and book the net with a
`lender_statement` provenance that points back to the statement, use the `LenderStatement` aggregate in
the next section.

## Taking in a lender's statement

A statement lists what the lender says it settles: one line per advance, clawback or commission, and a
net. The `LenderStatement` aggregate takes a statement you have already translated, sets each line against
the lender facts you already hold, records what agrees and what does not, and books the net. It is a
check on the lender's figures, not a way to book the advances themselves: those are recorded on their
`LenderAdvance` as the lender reports them.

1. **Translate the file into lines.** The format is the lender's, so the translation is yours. Each line is
   a `LenderStatementLine`: the lender's reference and a signed amount, positive when the lender pays the
   business and negative when the business owes the lender. A line of zero is refused.
2. **Resolve the facts by reference.** For each line, load the `Transaction`s you recorded under that
   reference id, and hand in only those, in `LenderStatementFacts::of()`.
3. **Derive the id from the lender and the statement's reference.**
4. **Ingest.**
5. **Book `recordedTransaction()`**, when there is one.
6. **React to a discrepancy.**

```php
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Financing\LenderStatementFacts;
use JoelButcher\Billing\Contracts\Financing\LenderStatementId;
use JoelButcher\Billing\Contracts\Financing\LenderStatementLine;
use JoelButcher\Billing\Contracts\Financing\LenderStatementReport;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Financing\Command\IngestLenderStatement;
use JoelButcher\Billing\Infra\Financing\LenderStatement;
use JoelButcher\Ledger\Contracts\TransactionId;

$lender = Provider::fromString('acme_lender');

// 1. The lender's file, translated. Yours to write; the lines are signed from your side.
$report = new LenderStatementReport(
    $lender,
    'STMT-2026-11',                                 // the lender's reference for the statement
    Money::of('855.00', 'GBP'),                     // the net it says it settles
    $issuedAt,
    new LenderStatementLine(new ExternalRef($lender, 'advance', 'ADV-1'), Money::of('900.00', 'GBP')),
    new LenderStatementLine(new ExternalRef($lender, 'commission_clawback', 'COM-1'), Money::of('-45.00', 'GBP')),
);

// 2. The facts you hold under those references, and only those: your own lookup, by reference id.
$known = [];

foreach ($report->lines as $line) {
    foreach ($ledgerFacts->forLenderReference($lender, $line->reference->id) as $transaction) {   // yours
        $known[] = $transaction;
    }
}

// 3. One stream per lender and statement, so a redelivered statement meets the stream that exists.
$statementId = LenderStatementId::fromString('stmt:' . $lender->value . ':' . $report->reference);

// 4. Ingest. The net's transaction id is derived too, so a retried booking names the same transaction.
$statement = LenderStatement::ingest(new IngestLenderStatement(
    statementId: $statementId,
    report: $report,
    netTransactionId: TransactionId::fromString('txn_' . $statementId->value),
    facts: LenderStatementFacts::of(...$known),
));

$statements->persist($statement);   // your LenderStatementRepository; a redelivery fails here, before booking

// 5. Book the net, if the statement had one. Better still, from a billing.lender_statement.net_recorded
//    subscriber, so a crash between persist and this line cannot leave the net unposted.
$statement->recordedTransaction()->inspect(
    fn($net) => $ledger->recordTransaction($net, $policies->post($net, $chart))->expect('the period is open'),
);
```

`ingest()` reconciles before it records anything. It then records, in this order,
`billing.lender_statement.ingested`; a `.line_matched` for each line whose figure agrees with the facts you
handed in under its reference; a `.discrepancy_detected` for each disagreement; and either `.net_recorded` or `.netted_to_zero`. After that
the statement is read-only: `matchedLines()`, `discrepancies()`, `isReconciled()`, `recordedTransaction()`
and `nettedToZero()` report what happened. `isReconciled()` is true only when there are no discrepancies,
so check it, not `matchedLines()`, to know whether the statement agreed.

**How a line is matched.**

- **By lender and reference id.** Every fact you hand in must be the statement lender's, so a line's
  facts are found by its reference id alone. The reference `type` is not compared: it is how you labelled
  the fact, and the lender's file need not repeat it.
- **Then by the signed amount.** A line is matched only when its amount equals the sum of the facts under
  that id, signed from the business's side: `lender_advance` and `commission` positive;
  `advance_clawback`, `commission_clawback` and `refund_to_lender` negative. A line whose reference a fact
  carries but whose figure differs is flagged as an `amount_mismatch` and is not matched, so each line is
  exactly one of matched, `unmatched_line` or `amount_mismatch`. (Settlement differs on purpose: its
  mismatched line still owes its fee fact, so it counts as matched there.)
- **Two facts under one reference id are summed.** An early ending records a refund to the lender and an
  advance clawback under one reference, and the lender states one figure for it. The statement's lines
  are compared with that sum, so if two unrelated advances share a reference id, they are summed into one
  figure and a line for one of them reads as an `amount_mismatch`. Give each advance its own reference.

**What it flags.** Each disagreement is recorded as a `billing.lender_statement.discrepancy_detected`
and the statement is not refused:

| Kind | When |
|---|---|
| `unmatched_line` | No fact you handed in carries the line's reference id: a fee, a carried balance, an advance you never recorded. It is flagged, not booked. |
| `amount_mismatch` | A fact carries the reference, but the line states another figure. Both figures travel with the event. |
| `net_mismatch` | The lines do not add up to the net the lender declared. |

A known fact that no line mentions is not a discrepancy: a statement need not list everything the lender
has ever paid.

**The net is booked from the statement.** Book `recordedTransaction()` and nothing else for that
statement: don't also build a `lender_settlement` or `lender_payment` for it with
`LenderSettlementTransactionFactory` or `LenderStatementNet::of()`, or the same money is posted twice.

**The net is booked whatever the discrepancies.** That money moved, so the disagreement is raised beside
it, not instead of it. The sign rules are those of `LenderStatementNet::of()`: a positive net is a
`lender_settlement`, a negative net a `lender_payment` for the figure unsigned, and zero records
`billing.lender_statement.netted_to_zero` and no transaction. What is different is the provenance:
`LenderStatementNet::fromStatement()` books with `ProvenanceType::LenderStatement`, whose reference is the
statement's id, so the ledger entry traces back to the stream. `of()` is unchanged and books with `manual`
provenance, for a net you book by hand.

**Wiring is not a discrepancy.** Hand in only the statement lender's facts, in the statement's currency,
only lender advance types (`lender_advance`, `commission`, `advance_clawback`, `commission_clawback`
and `refund_to_lender`), and each transaction once. Anything else is refused with
`InvalidArgumentException` before anything is recorded; see [What it refuses](#what-it-refuses) for why
each one is.

**Booking once is the event store's job.** The aggregate does not remember statements. Deriving the id from
the lender and the statement's reference means a redelivered statement starts a stream that already
exists, and your event store's version check refuses it at `persist()`, before you book anything, so
nothing is booked again. The hazard is the other way round: a crash between `persist()` and booking
leaves the net recorded on the statement but never posted, and a redelivery cannot repair it because it
is refused. Book the net from a `billing.lender_statement.net_recorded` subscriber, or retry the booking
idempotently by the net's derived transaction id.

Your policy decides what a discrepancy means. A mismatch can be the lender's error, a fact you have not
yet recorded or a fee you have not modelled. Subscribe to `billing.lender_statement.discrepancy_detected`
and decide, for each, whether to query the lender, record the missing fact on its advance or accept the
lender's figure. Nothing in the core corrects a figure for you.

**A statement's discrepancies are fixed once it is taken in.** They describe the statement against the
facts you handed in at `ingest()`, and the statement is never checked again. Recording the missing fact on
its advance afterwards corrects the advance, not the statement: a statement that arrived before its
advance's fact keeps its `unmatched_line`, and `isReconciled()` stays false. Taking the statement in again
does not help, because its id is derived from the lender and the reference, so `persist()` refuses it.
Close the discrepancy in your own workflow, where you decided what it meant.

## Agents introducing a lender

An agent that collects money for a principal and introduces a customer to a lender uses the same calls,
with three points to watch on the agency chart (see [Agency](ledger.md#agency)):

- **A refund to the lender is decided on the placement.** `refund_to_lender` reverses a supply, so take
  the transaction `refundToLender()` produced, decide it on the order's placement with `reverse()`, and
  post the split it recorded with `AgencyPostingPolicy::postReversal()`, like any other reversal
  (see [Reversing a placement](ledger.md#reversing-a-placement)). The principal's share, the commission
  and the tax come back out of the accounts they were placed in; the credit side is
  `lender_clearing:{lender}`.
- **The lender's commission is the agent's income from the lender.** `commission` credits
  `commission_income:{lender}`, apart from the principal's commission in `commission_income:{principal}`,
  and a `commission_clawback` takes it back out of the same account. Never book it against `revenue`:
  on the agency chart `revenue` is `fee_income`, so it would come out of the agent's fee.
- **Settlement lands on the routed basis.** On the segregated chart the `lender_settlement` bank leg
  lands in the account of the basis your `HoldingBasisRouting` gives the lender, for example with
  `BasisPerProvider` routing `acme_lender`. A `lender_payment` routes the same way, its bank leg coming
  out of that basis through `payoutBank()`. Route the lender's money to one basis for its whole life.

## What it refuses

The advance throws `DomainException` before anything is recorded, so a refused call leaves the stream as
it was:

| Refusal | Why |
|---|---|
| An amount that is zero or negative | Every fact is money that moved |
| An amount in another currency than the advance | The running totals are in one currency |
| A reference whose provider is not the advance's lender | The reference picks the `lender_clearing` account a posting reaches |
| An advance that names no order, or one order twice | There would be nothing, or something twice, to pay |
| A reference already recorded for another kind of fact | One reference is one lender fact |
| A reference already recorded for another amount, or in another currency | One reference is one lender fact; an exact repeat records nothing instead |
| Commission taken back beyond the commission recorded | The lender cannot take back more than it paid |
| Clawbacks and refunds to the lender beyond the advance | An advance cannot give back more than it brought in |

A refund to the lender whose tax is more than its gross, or in another currency, is refused with
`InvalidArgumentException` from the `Transaction` it would build, also before anything is recorded.

A lender statement refuses with `InvalidArgumentException`, also before anything is recorded. The report
and its lines refuse when you build them; the reconciliation refuses a fact you hand in to `ingest()`:

| Refusal | Why |
|---|---|
| A line of zero | A line is money the lender says moved |
| A statement with an empty reference | The statement's id and its net's external reference are derived from it |
| A line in another currency than the net | The lines are summed against the net |
| A line naming another lender | One statement is one lender's |
| The same line reference twice | A line is the lender's one figure for a resource |
| A fact of another lender | Found by reference id alone, it could settle a line it has nothing to do with |
| A fact in another currency than the statement | It cannot be summed with the line |
| A fact that is not a lender advance type | It has no direction to sum by |
| The same transaction handed in twice | It would be summed twice and raise a false `amount_mismatch` |

Assert these refusals with `AggregateScenario::thenFailsWith()` and a message substring. See
[Testing](../testing.md).

## Who owns what

| Concern | Owner |
|---|---|
| Eligibility, underwriting, referral, offer, signature and its expiry, cooling-off timing | You, with the lender |
| Recourse, default, arrears, collection model, instalments, APR | You, with the lender |
| Commission rates, settlement figures, early-settlement terms | The lender, recorded by you |
| Pausing and resuming collection while finance is pending | You (`SuspendSettlement` and `ResumeSettlement`); the core stands the deadline down and re-arms it |
| Recording the amounts, the caps, provenance, allocation and ledger postings | The core |
| The tax on a refund to the lender | You state it; the core relieves exactly that |
| Translating the lender's file, and resolving the facts each line is set against | You |
| Setting each line against those facts, flagging the differences, and booking the net | The core (`LenderStatement`) |
| What a discrepancy means, and what to do about it | You |

## Next

- [Allocation](allocation.md): how the advance pays the order.
- [Process managers](process-managers.md): running `LenderAdvanceProcess` and
  `LenderAdvanceReturnProcess`.
- [Ledger](ledger.md#money-from-and-back-to-a-lender): the lender postings in full.
