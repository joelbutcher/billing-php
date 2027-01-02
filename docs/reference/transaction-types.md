# Transaction types

Every money movement the ledger records is a `Transaction`, and every transaction has a type: a
charge, a refund, a gateway fee, a payout and so on. This page lists all 34 types the core ships,
the name each one is stored under, and how each posts under the default chart of accounts.

The table is checked by a test against the registry, so it cannot drift from the code.

## How types work

`TransactionType` is an interface, not an enum. Each type is a small stateless class under
`JoelButcher\Billing\Contracts\Ledger\TransactionTypes` that answers three questions about itself:

- `wireName()`: the name stored in `billing.ledger.transaction_recorded`, such as `charge`;
- `direction()`: `Direction::Forward` or `Direction::Reverse`;
- `forwardPair(PostingContext)`: the two accounts it moves money between.

A reverse type returns the *same* pair as the type it undoes and lets its direction swap the sides.
`ChargebackReversal` returns the `Chargeback` pair, for example, and posts it the other way round.
Posting code reads `PostingContext::postingPair()`, which applies the direction for you.

```php
use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\WriteOff;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\DefaultChartOfAccounts;
use JoelButcher\Billing\Core\Ledger\PostingPolicies;
use JoelButcher\Ledger\Contracts\Provenance;
use JoelButcher\Ledger\Contracts\TransactionId;

// Give up a receivable nobody is going to pay.
$writeOff = new Transaction(
    TransactionId::fromString('txn-0001'),
    new WriteOff(),
    Money::of('90.00', 'GBP'),
    new ExternalRef(Provider::fromString('internal'), 'write_off', 'wo-0001'),
    new Provenance(ProvenanceType::Manual, 'collections-review-42'),
    Instant::of(1_767_225_600),
);

$entry = PostingPolicies::default()->post($writeOff, new DefaultChartOfAccounts());
// Dr bad_debt 90.00 / Cr accounts_receivable 90.00

// $ledger is a Ledger, retrieved from your LedgerRepository.
// Returns Result<JournalSource, ClosedAccountingPeriod>.
$ledger->recordTransaction($writeOff, $entry)->expect('the period is open');
```

A transaction amount is always strictly positive. Which way the money moves comes from the type,
never from the sign.

### Wire names are frozen

The wire name is written into every `billing.ledger.transaction_recorded` event, and replay uses
`TransactionTypeNames::default()` to turn it back into a type. **These names are frozen from `v0.1.0`**:
a class can be renamed, but its wire name will not change and will not be reused. See
[Stability](../stability.md).

### Retired wire names

Four names were retired before the first public release: `adjustment`, `finance_settlement`, `clawback`
and `remittance`. They stay reserved in `TransactionTypeNames::RETIRED`, so they are never registered
again, and the ledger refuses to record a new fact of any of them.

Each is held by a small read-only type under `JoelButcher\Billing\Contracts\Ledger\RetiredTransactionTypes`
(`Adjustment`, `FinanceSettlement`, `Clawback` and `Remittance`), so a stored fact carrying one of these
names still reads back. How they posted was not kept, so these types have no direction and no accounts:
`direction()` and `forwardPair()` throw `UnsupportedTransactionType`. They are not in the table below.

### Adding your own types

`TransactionTypeNames::default()` holds the 34 types below plus any you add with
`TransactionTypeNames::register()`, once, at boot. Your wire names must start with `x_`
(`TransactionTypeNames::RESERVED_PREFIX`), a prefix the core never uses, so no name of yours can
collide with one the core ships now or adds later. `Ledger::recordTransaction()` checks
every type against the registry before it records anything, so a type you have not registered is
refused with the ledger's `UnsupportedTransactionType` rather than written into history that could not be read
back. [Extending](../extending.md#adding-your-own-transaction-types) shows how.

If a shipped type posts to the wrong accounts for your business, keep the type and change the
posting: register your own `PostingPolicy` for it with `PostingPolicies::default()->override($type, $policy)`.
The [Ledger guide](../guides/ledger.md) and [Extending](../extending.md) show how.

### Types that may carry tax

Five types implement `ReversesSupply`: `refund`, `refund_to_balance`, `refund_to_lender`,
`credit_note` and `price_reduction`. They undo part of a taxable sale, so a `Transaction` of one of
these types may carry a per-tax-code breakdown (the last constructor argument). The default posting
policy then splits the debit: the net reverses income and each code's tax relieves
`tax_liability:{code}`.

Two types implement `RecordsSupply`: `additional_charge` and `refund_reversal`. Each adds to a taxable
sale (a reversed refund stands the sale it undid again), so it may carry the tax it raises. The default posting policy splits the credit: the net is revenue and each code's
tax is credited to `tax_liability:{code}`. Every code on a charge must be zero or positive.

You supply the tax in both cases; the core never works it out. A transaction of any other type that
is given a tax breakdown throws `InvalidArgumentException`. Write-offs and goodwill credits are
deliberately excluded, because the tax on them is still owed.

## Reading the table

- **Direction** is what `direction()` returns.
- **Posts as** shows the debit and credit a transaction actually produces under
  `DefaultPostingPolicy` and `DefaultChartOfAccounts`, after the direction has been applied. Account
  codes with a colon are dimensioned: `{provider}` is the provider on the transaction's
  `ExternalRef` (the gateway or the lender), `{residency}` is the customer-balance residency
  (`internal` under the default policy), and `{bank}` comes from the `PayoutBankRouting` you give the
  policy (`SingleBank`, which uses `default`, unless you configure otherwise).
- **Typically produced by** names the core factory or flow that builds transactions of that type.
  "You" means no core code builds it: your own handler constructs the `Transaction`.

| Wire name | Class | Direction | Posts as (Dr / Cr) | Typically produced by |
|---|---|---|---|---|
| `charge` | `Charge` | Forward | Dr `gateway_clearing:{provider}` / Cr `accounts_receivable` | `PaymentTransactionFactory::fromCaptured()` (card capture) and `fromConfirmed()` (confirmed direct debit) |
| `refund` | `Refund` | Forward | Dr `refunds` / Cr `gateway_clearing:{provider}`; may carry tax | `RefundTransactionFactory::forSucceededRefund()` for a refund paid back through the gateway |
| `fee` | `Fee` | Forward | Dr `gateway_fees:{provider}` / Cr `gateway_clearing:{provider}` | `Settlement::ingest()`, one per matched report line with a fee |
| `payout` | `Payout` | Forward | Dr `bank:{bank}` / Cr `gateway_clearing:{provider}` | `Settlement::ingest()`, for the report's declared payout |
| `chargeback` | `Chargeback` | Forward | Dr `chargebacks` / Cr `gateway_clearing:{provider}` | `PaymentTransactionFactory::fromDisputed()` |
| `chargeback_reversal` | `ChargebackReversal` | Reverse | Dr `gateway_clearing:{provider}` / Cr `chargebacks` | You, when a dispute is resolved in your favour |
| `additional_charge` | `AdditionalCharge` | Forward | Dr `accounts_receivable` / Cr `revenue`; may carry tax | You, to charge a customer more outside an order |
| `balance_credit` | `BalanceCredit` | Forward | Dr `accounts_receivable` / Cr `customer_balance:{residency}` | `CreditSource::Overpayment` and `CreditSource::Prepayment`, via `toLedgerTransactionType()` |
| `balance_debit` | `BalanceDebit` | Reverse | Dr `customer_balance:{residency}` / Cr `accounts_receivable` | You, when stored balance is applied against what a customer owes |
| `lender_advance` | `LenderAdvance` | Forward | Dr `lender_clearing:{provider}` / Cr `accounts_receivable` | `LenderAdvanceTransactionFactory::forAdvance()`, through the `Infra\Financing\LenderAdvance` aggregate's `fund()` |
| `advance_clawback` | `AdvanceClawback` | Forward | Dr `clawbacks` / Cr `lender_clearing:{provider}` | `LenderAdvanceTransactionFactory::forClawback()`, through `recordClawback()` |
| `commission` | `Commission` | Forward | Dr `lender_clearing:{provider}` / Cr `commission_income:{provider}` | `LenderAdvanceTransactionFactory::forCommission()`, through `recordCommission()` |
| `principal_remittance` | `PrincipalRemittance` | Forward | Dr `principal_creditor:{provider}` / Cr `bank:{bank}`; agency chart only | `RemittanceTransactionFactory::forPrincipal()` |
| `dispute_fee` | `DisputeFee` | Forward | Dr `dispute_fees:{provider}` / Cr `gateway_clearing:{provider}` | `PaymentTransactionFactory::fromDisputeFeeCharged()` |
| `write_off` | `WriteOff` | Forward | Dr `bad_debt` / Cr `accounts_receivable` | You, when a receivable is uncollectable |
| `goodwill_credit` | `GoodwillCredit` | Forward | Dr `goodwill_credits` / Cr `customer_balance:{residency}` | `CreditSource::Goodwill`, via `toLedgerTransactionType()` |
| `credit_note` | `CreditNote` | Forward | Dr `credit_notes` / Cr `customer_balance:{residency}`; may carry tax | `CreditNoteTransactionFactory::forNettedCredit()`, and `CreditSource::CreditNote` |
| `refund_reversal` | `RefundReversal` | Reverse | Dr `gateway_clearing:{provider}` / Cr `refunds`; may carry tax | `RefundTransactionFactory::forReversedRefund()` when the provider fails a refund it had reported as succeeded |
| `refund_to_balance` | `RefundToBalance` | Forward | Dr `refunds` / Cr `customer_balance:{residency}`; may carry tax | `RefundTransactionFactory::forSucceededRefund()` for a refund to the customer balance, and `CreditSource::RefundToBalance` |
| `fee_reversal` | `FeeReversal` | Reverse | Dr `gateway_clearing:{provider}` / Cr `gateway_fees:{provider}` | `Settlement::ingest()`, for a negative fee on a report line |
| `payout_reversal` | `PayoutReversal` | Reverse | Dr `gateway_clearing:{provider}` / Cr `bank:{bank}` | `Settlement::ingest()`, for a negative declared payout |
| `transfer_to_operating` | `TransferToOperating` | Forward | Dr `operating_bank:{bank}` / Cr `{held bank}:{bank}`; segregated chart only | `OperatingTransferTransactionFactory::toOperating()` |
| `transfer_from_operating` | `TransferFromOperating` | Forward | Dr `{held bank}:{bank}` / Cr `operating_bank:{bank}`; segregated chart only | `OperatingTransferTransactionFactory::fromOperating()` |
| `balance_payout` | `BalancePayout` | Forward | Dr `customer_balance:{residency}` / Cr `gateway_clearing:{provider}` | `BalancePayoutTransactionFactory::forWithdrawal()`, when unused balance is paid back through the gateway |
| `chargeback_recovery` | `ChargebackRecovery` | Forward | Dr `accounts_receivable` / Cr `chargebacks` | `ChargebackRecoveryTransactionFactory::forRecovery()`, when a top-up is charged back |
| `chargeback_recovery_reversal` | `ChargebackRecoveryReversal` | Reverse | Dr `chargebacks` / Cr `accounts_receivable` | `ChargebackRecoveryTransactionFactory::forRestoration()`, when that dispute is won |
| `write_off_reversal` | `WriteOffReversal` | Reverse | Dr `accounts_receivable` / Cr `bad_debt` | `ChargebackRecoveryTransactionFactory::forRestoredWriteOff()`, when a written-off top-up chargeback's dispute is won |
| `principal_tax_remittance` | `PrincipalTaxRemittance` | Forward | Dr `principal_tax_creditor:{provider}` / Cr `bank:{bank}`; agency chart only | `RemittanceTransactionFactory::forPassedThroughTax()` |
| `lender_settlement` | `LenderSettlement` | Forward | Dr `bank:{bank}` / Cr `lender_clearing:{provider}` | `LenderSettlementTransactionFactory::forSettlement()`, when a lender pays into the bank |
| `lender_payment` | `LenderPayment` | Forward | Dr `lender_clearing:{provider}` / Cr `bank:{bank}` | `LenderSettlementTransactionFactory::forPayment()`, when you pay a lender what you owe it; `LenderStatementNet` picks between this and `lender_settlement` by the sign of a statement's net |
| `refund_to_lender` | `RefundToLender` | Forward | Dr `refunds` / Cr `lender_clearing:{provider}`; may carry tax | `LenderAdvanceTransactionFactory::forRefundToLender()`, through `refundToLender()`, when a supply a lender paid for is undone and the money goes back to the lender |
| `commission_clawback` | `CommissionClawback` | Forward | Dr `commission_income:{provider}` / Cr `lender_clearing:{provider}` | `LenderAdvanceTransactionFactory::forCommissionClawback()`, through `recordCommissionClawback()`, when a lender takes back commission it paid |
| `shortfall_waiver` | `ShortfallWaiver` | Forward | Dr `waivers` / Cr `accounts_receivable` | `ShortfallWaiverTransactionFactory::forWaiver()`, when the business chooses not to collect what an order still owes; allocate it with `FundingSourceRef::waiver()` so the order reads as paid |
| `price_reduction` | `PriceReduction` | Forward | Dr `credit_notes` / Cr `accounts_receivable`; may carry tax | You, to reduce an unpaid receivable because the price was overstated |

## Notes on specific types

**A `shortfall_waiver` is a decision, a `write_off` is a failure.** A write-off books a receivable you
could not collect as `bad_debt`. A waiver books what the business chose not to collect as `waivers`, so
a bad-debt ratio stays a measure of collection. Neither relieves tax: the sale stands, so its tax stays
owed. When to waive is yours to decide; the core only records it.

**Lender money nets in `lender_clearing:{provider}`.** An advance and commission are what the
lender owes you; a `lender_settlement` is the lender paying it into the bank, and a `lender_payment`
is you paying the lender; an `advance_clawback`, `refund_to_lender` or `commission_clawback` is money
you owe back. The account may go
negative when you owe the lender more than it owes you. The core does not match a settlement to
the advances it covers. Use `refund_to_lender` when the sale itself is undone (it relieves the
tax you give it), and `advance_clawback` when the sale stands and part of the advance goes back.

**`balance_payout` repays a debt, it reverses nothing.** Unused stored balance is money you owe the
customer. Paying it back to the card lowers that liability and the gateway pays it out, so neither
`refunds` nor `accounts_receivable` moves. Do not record a withdrawal as a `refund` plus a
`balance_debit`: that reverses income the customer was never charged and leaves receivables out by the
same amount until something else corrects it.

**`principal_remittance` needs an agency chart.** It settles money collected on a principal's behalf
and paid onward to them, so it debits the principal account that an agency placement credited.
Only an `AgencyChart` has that account; on any other chart, posting a remittance throws
`UnsupportedTransactionType`. On the plain agency chart `bank:{bank}` is named
`held_money_bank:{bank}`. A remittance is recorded as given: paying more than is owed leaves the
principal account in debit. On the segregated chart the bank is the one the money's holding basis
requires, so a remittance of money held as the principal's agent leaves `principal_money_bank:{bank}`.

**`principal_tax_remittance` is the tax half of paying a principal.** When a principal settles a tax
code with the authority itself, placements credit that code's tax to `principal_tax_creditor:{provider}`
rather than `tax_liability:{code}`, and this type pays it over. It posts exactly as `principal_remittance` does,
from the principal's tax account instead of its share, and needs an agency chart for the same
reason. One bank payment that covers both is recorded as a `principal_remittance` and a
`principal_tax_remittance` with the same payment reference. Their external references differ (type
`principal_remittance` for the share, `principal_tax_remittance` for the tax; both are permanent), so reconciliation never matches one against
the other; a bank reconciliation groups the pair by provenance, which carries the payment reference, and
sums them. Each is recorded as given.
The core builds in no regime's rules for money held for others. See [Money held for
others](../../README.md#money-held-for-others).

**`transfer_to_operating` and `transfer_from_operating` need the segregated chart.** They move money between
the business's own `operating_bank:{bank}` and the account holding money for others, which is
`customer_money_bank:{bank}` for money held for customers and `principal_money_bank:{bank}` for money held as a
principal's agent, as the `HoldingBasisRouting` the chart is built with decides. Both legs use the same
`{bank}` reference. On any other chart they throw `UnsupportedTransactionType`, and money routed to the
`Own` basis throws `UnroutablePayout`, since moving the business's money to itself is a wiring error.
The external reference's type records why the money moved (`commission`, `shortfall`, …).

**`refund` and `refund_to_balance` carry the tax the refund states.** A `RequestRefund` with
`taxes`, bounded by the reversed line's position, produces a transaction carrying them, so the net
reverses income and the tax relieves `tax_liability:{code}`. A refund that states no tax reverses its
whole gross as income, which is right for an untaxed sale. See
[Refunding a taxed supply](../guides/refunds.md#refunding-a-taxed-supply).

**`chargeback_recovery` and `chargeback_recovery_reversal` are for top-ups.** A chargeback on a
top-up takes back the customer's own prepayment, so after the usual `chargeback` it is moved from
`chargebacks` to `accounts_receivable` for the whole claim. Whatever the balance still held is then
applied against it as an ordinary `balance_debit`, and the rest stays in receivables as what the
customer owes. A won dispute posts `chargeback_recovery_reversal` and `balance_credit` the same way,
beside the `chargeback_reversal`. `ChargebackRecoveryTransactionFactory` builds both pairs from the
balance's `billing.balance.chargeback_recovered` and `billing.balance.chargeback_recovery_restored`.

**Charts other than the default.** The pairs above use `DefaultChartOfAccounts`. Any
`ChartOfAccounts` implementation, including `AgencyChartOfAccounts` or your own, changes the
account codes but not which roles each type moves money between.
