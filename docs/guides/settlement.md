# Settlement

Gateways do not pay you charge by charge. They batch a period's activity into a **payout**, keep their
fees, net off refunds and chargebacks, and send a report saying what they paid into your bank. The
Settlement context takes that report, matches its lines to the transactions your ledger already holds,
records the fee and payout transactions it implies, and raises every disagreement it finds.

It **escalates disagreements, it never resolves them.** An unmatched line or a payout that does not add
up stays visible until a person deals with it. Nothing in the core nets it off or writes it back.

Every rule on this page also has a worked scenario in
[`features/settlement.feature`](../../features/settlement.feature) (plain-English scenarios, written in Gherkin and run by the test suite with Behat).

## Ingesting a report

One settlement aggregate is created per report. It does all its work in the factory:

```php
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Settlement\ReconciliationFacts;
use JoelButcher\Billing\Contracts\Settlement\SettlementId;
use JoelButcher\Billing\Contracts\Settlement\SettlementLine;
use JoelButcher\Billing\Contracts\Settlement\SettlementLineType;
use JoelButcher\Billing\Contracts\Settlement\SettlementReport;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Infra\Settlement\Settlement;

$acme = Provider::fromString('acme');

$report = new SettlementReport(
    $acme,
    new ExternalRef($acme, 'payout', 'po_1'),
    Money::of('97.00', 'GBP'),                 // what the gateway says it paid out
    $settledAt,
    new SettlementLine(
        SettlementLineType::Charge,
        new ExternalRef($acme, 'charge', 'ch_1'),
        Money::of('100.00', 'GBP'),            // gross
        Money::of('3.00', 'GBP'),              // fee the gateway kept
    ),
);

$settlement = Settlement::ingest(
    SettlementId::fromString($ids->ulid()),
    $report,
    $ids,                                      // your IdGenerator, for the fee and payout transaction ids
    ReconciliationFacts::of(...$knownTransactions),
);

$settlements->persist($settlement);
```

Translating the provider's file into a `SettlementReport` is your adapter's job, in the same place you
translate webhooks. The core never parses a provider's format.

`IngestSettlementReport` (id, report, facts) is the matching command DTO if you route ingestion through a
command bus. Your handler for it calls `Settlement::ingest()` and supplies the `IdGenerator`.

## Lines

Each `SettlementLine` has a type, the gateway reference it settles, a signed gross and a signed fee.

**The gross is signed, and the type decides which sign is allowed.** A charge pays you; a refund takes
money back. Both appear in one payout file, so a magnitude alone could not tell them apart. Zero is
refused for every type.

| `SettlementLineType` | Wire value | Gross must be |
|---|---|---|
| `Charge` | `charge` | positive |
| `ChargebackReversal` | `chargeback_reversal` | positive |
| `ReserveRelease` | `reserve_release` | positive |
| `MerchantTopUp` | `merchant_top_up` | positive |
| `Refund` | `refund` | negative |
| `Chargeback` | `chargeback` | negative |
| `DisputeFee` | `dispute_fee` | negative |
| `ReserveHold` | `reserve_hold` | negative |
| `Adjustment` | `adjustment` | either, but not zero |

**The fee is signed and unconstrained.** A positive fee is money the gateway kept. A negative fee is money
it handed back, as happens when a refund returns the original processing fee. The core records what the
report says.

A line's `net()` is gross minus fee. The report's `expectedPayout()` is the sum of every line's net, and
may be negative: a period whose refunds outweigh its sales ends with the gateway taking money back out
of your bank.

The report constructor checks that it has at least one line, that every line is in the payout's currency,
and that every reference belongs to the report's provider. It throws `InvalidArgumentException` if not.

## Reconciliation facts

The core queries nothing. You resolve, from your own ledger projection, the transactions this report
might settle and pass them in:

```php
$facts = ReconciliationFacts::of(...$knownTransactions)
    ->outstanding(...$overdueTransactions);
```

- **`of(...)`**: the transactions report lines are matched against. Usually everything recorded for this
  provider that has not yet been settled. An empty set is allowed; every line then becomes an unmatched
  line.
- **`outstanding(...)`**: transactions you have been carrying unsettled for long enough that you want
  them chased. Any of these the report does not settle raises an *unsettled transaction* discrepancy.
  This is the control that catches a gateway quietly withholding money. How long is too long is your
  decision; the core reads no clock. Each must also be in the known set, and `outstanding()` replaces
  rather than adds to any earlier call, so pass them all at once.

### How a line matches

A line matches the first known transaction whose `externalRef` equals the line's `reference`. The
transactions the core produces keep the provider's reference: a capture's charge reference for a
`charge`, the dispute reference for a `chargeback`. So build line references the same way your
translator built the capture and dispute references.

A matched line whose gross differs from the ledger amount is still matched, and also raises an *amount
mismatch*. The comparison is on magnitudes, because a ledger transaction is always positive and carries
its direction in its type.

Refund transactions produced by the [Refunds](refunds.md) context are linked to the **original charge's**
reference, not to a reference of their own. A payout row for a refund that uses the provider's refund id
therefore matches nothing, and one that uses the charge's id lands on the charge. In this release,
expect refund rows to surface as discrepancies for a person to confirm.

## What it records

| Fact | When | Transaction type |
|---|---|---|
| `billing.settlement.report_ingested` | Always, first | none |
| `billing.settlement.line_matched` | Each line that matched a known transaction | none (the money was already recorded) |
| `billing.settlement.fee_recorded` | Each **matched** line with a non-zero fee | `fee` if positive, `fee_reversal` (of the magnitude) if negative |
| `billing.settlement.payout_recorded` | A non-zero declared payout | `payout` if positive, `payout_reversal` (of the magnitude) if negative |
| `billing.settlement.discrepancy_detected` | Each disagreement | none |

An unmatched line records no fee. Its fee travels on the discrepancy, so nothing is lost.

Read the results back from the aggregate:

| Method | Returns |
|---|---|
| `matchedLines()` | The matched lines, in report order |
| `unmatchedLines()` | The unmatched lines, in report order |
| `lineStatus(ExternalRef)` | `Option<SettlementLineStatus>`: `matched`, `unmatched`, or `None` if no line references it |
| `recordedTransactions()` | The fee and payout transactions, fees first in report order, then the payout |
| `discrepancies()` | Every disagreement, in a fixed order (below) |
| `isReconciled()` | `true` when there are no discrepancies of any kind |
| `provider()`, `payout()`, `declaredPayout()`, `settledAt()` | The report's own values |

### Posting the transactions

Post each recorded transaction to the ledger:

```php
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\PostingPolicies;

$policies = PostingPolicies::default();
$chart = new DefaultChartOfAccounts();

foreach ($settlement->recordedTransactions() as $transaction) {
    $ledger->recordTransaction($transaction, $policies->post($transaction, $chart))->expect('the period is open');
}
```

If you hold the payout money for others on a segregated chart, a recorded fee leaves the held account
short by the fee. Ask `FeeFundingPolicy::dueFor()` after recording each one, and after recording a
`dispute_fee` from your payments flow; the
[Ledger guide](ledger.md#gateway-fees-taken-from-held-money) shows the loop.

| Type | Default posting |
|---|---|
| `fee` | Dr `gateway_fees:{provider}`, Cr `gateway_clearing:{provider}` |
| `fee_reversal` | the reverse of `fee` |
| `payout` | Dr `bank:{bank}`, Cr `gateway_clearing:{provider}` |
| `payout_reversal` | the reverse of `payout` |

The payout bank comes from the `PayoutBankRouting` the posting policy was built with. The default is
`SingleBank`, which routes everything to `bank:default`. To route by currency, give the default policy a
`BankPerCurrency` and use it as the fallback:

```php
use JoelButcher\Billing\Core\Ledger\BankPerCurrency;
use JoelButcher\Billing\Core\Ledger\DefaultPostingPolicy;

$policies = PostingPolicies::withFallback(
    new DefaultPostingPolicy(new BankPerCurrency(['GBP' => 'gbp_operating', 'EUR' => 'eur_operating'])),
);
```

A payout in a currency with no route throws `UnroutablePayout`. There is no fallback account on purpose:
a GBP payout cannot land in a EUR account. See the [Ledger guide](ledger.md).

When every line matched and the payout agreed, posting the period nets `gateway_clearing:{provider}` to
zero: the charges cleared into it, and the fees and payout cleared out.

## Discrepancies

`billing.settlement.discrepancy_detected` carries a `SettlementDiscrepancy` whose `kind` says what went wrong
and which fields are present:

| `SettlementDiscrepancyKind` | Wire value | Meaning | Carries |
|---|---|---|---|
| `UnmatchedLine` | `unmatched_line` | A line matched no known transaction | the whole line |
| `AmountMismatch` | `amount_mismatch` | A line matched but settles a different amount | the line and the ledger transaction |
| `PayoutMismatch` | `payout_mismatch` | The declared payout is not the lines' gross minus fees | declared and expected amounts |
| `UnsettledTransaction` | `unsettled_transaction` | A transaction you asked to have chased was not settled by this report | the ledger transaction |

They are listed line problems first (in report order), then any payout mismatch, then unsettled
transactions: everything wrong *with* the report before what is missing *from* it.

A matched line that disagrees on amount still records its fee and still counts towards the payout. The
gateway kept that money whatever the ledger says.

## Escalation

`SettlementReconciliationProcess` turns each discrepancy into a `SettlementDiscrepancyEscalated`
notification. It carries the settlement id, the whole discrepancy, the instant the report settled, and
`detectedBy`, the id of the `billing.settlement.discrepancy_detected` event behind it. Use `detectedBy` to
de-duplicate on your side; `kind()` is a convenient routing key for alerts.

The saga escalates each distinct event once and issues no commands. It never completes, because its
record of what it has escalated is what stops a redelivery paging someone twice. Two discrepancies that
look identical but come from different events (the same charge unmatched in two reports, say) are both
escalated. Deciding what an escalation means (a ticket, a page, a finance queue) is up to you.

See [Process managers](process-managers.md) for wiring it.

## What it refuses

| Refusal | How it surfaces |
|---|---|
| A line whose gross has the wrong sign for its type, or is zero | `InvalidArgumentException` from `SettlementLine` |
| A line fee in a different currency from its gross | `InvalidArgumentException` from `SettlementLine` |
| A report with no lines, mixed currencies, or references from another provider | `InvalidArgumentException` from `SettlementReport` |
| An outstanding transaction that is not also known | `InvalidArgumentException` from `ReconciliationFacts::outstanding()` |
| A known transaction whose type is not a registered transaction type | `UnsupportedTransactionType` from `ingest()`, before anything is recorded |

None of these are business outcomes. They all mean the report or the facts were built wrongly.

## Next

- [Ledger](ledger.md) for charts, posting policies and bank routing.
- [Transaction types](../reference/transaction-types.md) for every type and its wire name.
