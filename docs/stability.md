# Stability

What the betas promise, what can still change before `v1.0.0`, and what the package does not do yet.

- [Versioning](#versioning)
- [Frozen from v0.1.0](#frozen-from-v010)
- [May change before v1.0.0](#may-change-before-v100)
- [How a frozen identifier would change](#how-a-frozen-identifier-would-change)
- [Known limitations](#known-limitations)
- [Laravel](#laravel)
- [Supported PHP versions](#supported-php-versions)

---

## Versioning

Betas are numbered as `0.x` minor releases: `v0.1.0` is the first beta, `v0.2.0` the second, and so on.
The betas lead to `v1.0.0`.

- **What you store is frozen from `v0.1.0`**, because an event store or saga table you fill today must
  still read back after any later upgrade. The one exception before `v1.0.0` is saga state, which a beta
  may extend with a field you have to backfill (see [Saga state](#saga-state)).
- **The PHP you write against may still change from one beta to the next**, because a breaking change
  costs far less now than after `v1.0.0`. Every break is listed in the release notes and the
  [changelog](../CHANGELOG.md) with an upgrade note.
- **A patch release within a beta never breaks.** `v0.1.1` fixes bugs in `v0.1.0` and nothing else.
- **From `v1.0.0` the package follows [Semantic Versioning](https://semver.org)**: a patch release
  fixes bugs, a minor release adds without breaking, and only a major release breaks the PHP API.

`^0.1` takes the patch releases of `v0.1` on `composer update` and never a new beta, since Composer
treats each `0.x` minor as a breaking release. Moving to the next beta is a change to your constraint
(`^0.2`): read that beta's upgrade note first.

## Frozen from v0.1.0

These are storage and wire identifiers. Once one is written to your event store or saga state table,
it has to mean the same thing for as long as that data exists. From `v0.1.0` they will never be renamed
or change meaning. New ones may be added.

| What | Example | Where to find them all |
|---|---|---|
| Serialized event names | `billing.order.placed`, `billing.payment.captured` | [reference/event-names.md](reference/event-names.md) |
| Aggregate-root id type and aggregate type names | `billing.order_id`, `billing.order` | [reference/class-names.md](reference/class-names.md) |
| Transaction-type wire names | `charge`, `refund_to_balance` | [reference/transaction-types.md](reference/transaction-types.md) |
| `ProcessType` values | `order_settlement`, `refund_coordination` | [reference/sagas.md](reference/sagas.md) |
| `PayloadValues` encodings | `Money` as `['amount' => '42.00', 'currency' => 'GBP']`; `Instant` as `['second' => 1750000000, 'nano' => 0]` | `Core\Shared\PayloadValues` |
| Event payload keys and shapes | the keys `billing.order.placed` writes | each event's `toPayload()` |
| Backed-enum values stored in payloads | `OrderOrigin::Checkout` is stored as `checkout` | the list below |
| Lender statement stored names | the events `billing.lender_statement.ingested`, `.line_matched`, `.discrepancy_detected`, `.net_recorded` and `.netted_to_zero`; the id type `billing.lender_statement_id` and the aggregate type `billing.lender_statement` | [reference/event-names.md](reference/event-names.md#lender-statement), [reference/class-names.md](reference/class-names.md) |
| Persisted saga state fields | the fields of `OrderSettlementState` | the `*State` classes in `Contracts\Process` |
| Account codes of the shipped charts | `principal_creditor:{principal}`, `principal_tax_creditor:{principal}` | [guides/ledger.md](guides/ledger.md#charts-of-accounts) and the chart classes |
| Aggregate-root id prefixes | `agency_placement:`, `principal_terms:` | `AgencyPlacementId`, `PrincipalTermsId` |
| External reference types the core's factories and policies write | `principal_remittance` for the share and `principal_tax_remittance` for tax a principal settles itself (`RemittanceTransactionFactory`); `lender_settlement` and `lender_payment` for a lender's statement (`LenderSettlementTransactionFactory`); `shortfall_waiver` for a waived shortfall (`ShortfallWaiverTransactionFactory`); `gateway_fee` and `gateway_fee_returned` for the operating transfer a fee on held money leaves due (`FeeFundingPolicy`) | the factories and `FeeFundingPolicy`, [reference/transaction-types.md](reference/transaction-types.md) |
| Process and effect key encodings | `ProcessStateKey::key()` and `EffectKey::of()`: each part length-prefixed as `{byte length}:{value}`, in the order type, tenant, correlation, scope for a process and process key, event id, ordinal for an effect | `ProcessStateKey`, `EffectKey` |

**What the ledger package owns.** From `v0.2.0` the double-entry core comes from
[`joelbutcher/ledger`](https://github.com/joelbutcher/ledger-php), which freezes its own formats: the
payloads of its four events, the account, journal and period shapes inside them, and the `PayloadValues`
encodings billing has always used. Billing supplies the prefix its names are stored under,
`BillingClassNames::PREFIX` (`billing`), so the ledger's events, id type and aggregate type keep the names
billing stored before: `billing.ledger.*`, `billing.ledger_id` and `billing.ledger`. Billing pins the
result, and replays a set of streams written by `v0.1.2` byte for byte on every build. A reversal posted
from `v0.2.0` stores one new key, `reverses`; reversals stored earlier read back without it.

**Transaction-type wire names.** A shipped name is never reused for another type, and a name the
core retires stays reserved in `TransactionTypeNames::RETIRED`. The core never ships a name starting
`x_`: that prefix is reserved for the types you register yourself (see
[Extending](extending.md#adding-your-own-transaction-types)).

**Reserved event names.** `EventNames::RESERVED` holds names kept for events the core has not shipped
yet, so no class you map may claim one and each keeps the only meaning it will ever have:
`billing.balance.shortfall_refused` is the refusal of a claim by a limit on what a balance settles. Merging a
map that claims a reserved name throws.

**Withdrawals.** `billing.balance.withdrawal_*` events and the `balance_payout` transaction type always
mean money paid back to the charge that topped the balance up. A payout to anywhere else, such as a
bank transfer, will arrive as new event types and a new transaction type with their own id, never by
widening what a withdrawal means, so history you have already stored keeps reading the same way.

**Event payloads.** An existing key will not be removed, renamed or reinterpreted. A new key may be
added. When one is, the event will still read a stored payload that lacks it, so events recorded on
an earlier release stay readable.

**Enum values.** These backed enums are written into event payloads and read back with `::from()`.
Their string values are permanent. Cases may be added, never renamed.

| Context | Enums |
|---|---|
| Ordering | `OrderOrigin`, `DiscountKind`, `TaxTreatment`, `RelievingDocumentType` |
| Payments | `MethodFamily`, `DisputeOutcome`, `StoredCredentialInitiator` |
| Refunds | `RefundDestination`, and `RefundReason` from the gateway ports |
| Allocation | `FundingSourceKind` |
| CustomerBalance | `CreditSource`, `ShortfallReleaseReason` |
| Ledger | `AccountType`, `JournalSide` and `JournalSourceType` (frozen by `joelbutcher/ledger`, which adds `AccountType::Equity`), `ProvenanceType` (including `lender_statement`, the provenance of a net booked from a `LenderStatement`), `TaxSettlement` |
| Settlement | `SettlementLineType`, `SettlementDiscrepancyKind` |
| Financing | `LenderStatementDiscrepancyKind` (`unmatched_line`, `amount_mismatch`, `net_mismatch`) |

The phases the sagas keep are not written into a payload, but they are stored in saga state, so their
values are permanent in the same way: `SettlementPhase`, `PaymentCollectionPhase`,
`PaymentCompensationPhase`, `RefundOutcome` and `PrepaymentChargebackPhase` (`unstarted`, `watching`,
`awaiting_balance`, `recovering`, `recovered`, `restoring`), and `AdvanceReturnKind` (`clawback`,
`refund_to_lender`, `early_ending`), which `LenderAdvanceState::$kind` keeps.

**Stored values.** `EndingReason` is not an enum, but its value is stored as `reason` in every
`billing.lender_advance.ended_early` payload and in `LenderAdvanceState::$reason`. The three it ships
are permanent: `cancelled`, `settled_early` and `defaulted`. A reason of your own is yours to keep
stable.

### Saga state

You persist each saga's state in your own `ProcessStateStore`, usually by serializing the value object
`ProcessManager::state()` returns. Those objects (`OrderSettlementState`, `PaymentCollectionState`,
`PaymentCompensationState`, `RefundCoordinationState`, `LenderAdvanceState`, `LenderAdvanceReturnState`,
`SettlementReconciliationState`, `PrepaymentChargebackState`), the value types inside them and the enums
they use keep their fields and meaning from `v0.1.0`. No field is renamed, removed or reinterpreted.

A state class may gain a field. Usually it has a default, so state saved before the field existed still
rebuilds: have your mapper read a missing key as "not stored yet" rather than as corrupt data. Before
`v1.0.0`, a beta may instead add a **required** field, when no default would be safe. That release's
upgrade note says how to backfill the field from your event store, so a saga started before the upgrade
can still finish after it. `LenderAdvanceState::$kind` is one: a return's kind cannot be guessed, so
it is required, and a store backfills it from the event that started the return
(`billing.lender_advance.clawback_recorded` is `clawback`, `billing.lender_advance.refunded_to_lender`
is `refund_to_lender`; an advance's own state holds none). See
[Serializing state](integration.md#serializing-state). `LenderAdvanceState::$undone` and `$reason` have
defaults: state saved before them rebuilds with both as `None`, which is right for every return that
is not an early ending. Your state mapper must persist both. A mapper that drops them restores an
in-flight early ending with `undone` as `None`, and announcing that ending then fails. Native
`unserialize()` of a state saved before the fields existed does not run the constructor, so it leaves
them uninitialised rather than `None`: map the state instead, or backfill both as `None`.

`OrderSettlementState::$shortfall` is a field with a default: state saved before it existed rebuilds as
`None`. It holds a `ShortfallClaim`, whose fields (`balance`, `amount`, `recorded`, `settled`,
`released`, `settledAtRelease`, `releaseCommanded`, `superseded`) are persisted with the state and permanent in the same way.

A state enum may gain a case in a later release, as `SettlementPhase` has gained `paid` and
`expiring`. Read stored phases with
`::from()`, not with an exhaustive hand-written map, so a new case reads back without a code
change.

## May change before v1.0.0

Anything not listed above, including:

- class, interface and method names and signatures in `Contracts`, `Core`, `Infra` and `Testing`;
- port interfaces (`IdGenerator`, `ProcessStateStore`, the gateway capabilities, and so on), which
  may gain or change methods;
- command DTOs, policy classes and their static methods;
- the helpers in `Testing`, including the gateway fakes and `AggregateScenario`;
- exception messages. Match on exception types, not wording, outside your own tests.

Each such change will be in the changelog with what to do about it.

## How a frozen identifier would change

It would not be renamed. If an event's meaning ever has to change, the package adds a **new** event
with a new name beside the old one and keeps the old one readable for good. The same goes for a
transaction type, a `ProcessType` or an enum value. Your stored history never has to be migrated to
follow an upgrade.

## Known limitations

These are deliberate boundaries in the betas, not bugs. Each one is yours to handle, or a reason the
package may not fit.

**Money and accounting**

- **No foreign exchange.** No event carries a rate, there is no FX gain or loss account and nothing
  settles across currencies. Each order, payment and journal entry stays in its own currency.
- **Journal lines carry no dimensions.** A line has an account, an amount and a side. Customer,
  order or tenant reporting comes from your projections or from dimensioned account codes such as
  `gateway_clearing:{provider}`, not from fields on the line.
- **Agency covers placement, its reversal, remittance, segregated bank accounts, transfers with
  the operating account and the funding of gateway fees.** No regime's segregation, calculation,
  reconciliation or timing rules are built in: there is no calculation of what must be held, no
  reconciliation of held money, and nothing refuses a transfer your rules forbid. Whether an
  arrangement satisfies your regulator is your call. See
  [Money held for others](../README.md#money-held-for-others).
- **A transfer uses one bank reference for both legs.** `transfer_to_operating` and
  `transfer_from_operating` move money between `operating_bank:{ref}` and the held account under the same
  routed `{ref}`; an operating account under a different reference cannot be named.
- **Gateway fees are always yours to bear.** `FeeFundingPolicy` funds every fee taken from held money
  from the operating account, on both bases. A principal that has agreed to bear gateway fees on the
  `Principal` basis cannot be recorded yet.
- **A fee's funding transfer id is `{fee id}:funding`.** `FeeFundingPolicy` derives it from the fee, so a
  due asked before an upgrade and recorded after it keeps the same id.
- **Nothing settles `tax_liability:{code}` yet.** There is no transaction type for paying the tax you
  collected to the authority. Tax a principal settles itself is owed to the principal instead, on
  `principal_tax_creditor:{principal}`, and a `principal_tax_remittance` settles it.
- **Principal terms record only tax pass-through.** Each code's elections and revocations must run
  forward in time. A change not yet in effect can be withdrawn at its own instant only when you pass the
  `$asOf` instant you decide it at; without it, or once the change is in effect, it can only be ended from
  a later instant. A withdrawn election cannot be reinstated at the same instant. With `$asOf`, a change
  dated before it is refused as backdated.
- **Two terms changes at one instant: the later-recorded one wins.** A replacement leaves two
  `billing.principal_terms.*` events for a code at the same instant, and the one recorded later decides how the
  code is settled from then. This tie rule is part of the stored meaning of those events.
- **Concurrent reversals of one placement rely on your event store.** The placement's stream refuses
  reversals that together exceed it, but two decided at the same moment are kept apart only when your
  message repository refuses to persist a stale stream version. Extend
  `Testing\Contract\AgencyPlacementStoreTestCase` with your repository to prove it does; see
  [Testing](testing.md#the-agency-placement-store).
- **Nothing moves money between the customer-money and principal-money accounts.** A business holding
  customers' money for them that then owes part of it to a principal as agent cannot record that move.
- **Deferred revenue release is yours.** `DeferredRevenuePlacementPolicy` books the net to
  `deferred_revenue` at placement. Moving it to revenue on your recognition schedule is your job.
- **Only some balance movements have a ledger factory.** `CreditNoteTransactionFactory` builds the
  transaction for a credit-note balance credit, and `ChargebackRecoveryTransactionFactory` builds the
  transactions for a top-up's chargeback recovery and its restoration. For other balance credits and
  debits, build the `Transaction` yourself. `CreditSource::toLedgerTransactionType()` tells you which
  type to use.
- **A top-up's chargeback is recovered only from a linked prepayment.** `PrepaymentChargebackProcess` finds
  the balance through the `billing.balance.credited` that names the top-up payment
  (`CreditOrigin::prepaymentFor()`). A top-up credited with `CreditOrigin::of(CreditSource::Prepayment)`
  names no payment, so its chargeback is raised but nothing is recovered.
- **Only a top-up that names its capture is credited once.** `credit()` recognises a redelivered top-up
  by its payment and the gateway event that captured it (`prepaymentFor($payment, $charge, $capture)`). A
  prepayment that names no capture, including every one stored before captures were named, is credited
  each time it arrives. `pushGatewayCredit()` records a push once per refund or capture in the same
  way, but that cannot undo a second push you already made to the provider: pass the same refund or
  capture to the provider as its idempotency key.
- **Only an application that names itself is applied once.** `applyToOrder()` recognises a redelivery
  by the identity you pass as `$application`: the saga's `EffectKey` for a draw it commanded, or your
  own message id for one you make. An application that names nothing, including every one stored
  before applications were named, is applied each time it is called.
- **A redelivery for a different amount is still a redelivery.** Applying under an identity already
  applied records nothing and answers `Ok` with the amount first applied, whatever this call asked for,
  in the same way a repeated refund or capture credit records nothing. Compare the answer with what you
  asked for if a mismatch matters to you. `debitFor()` is stricter and throws on a different amount.
  The same identity for a different order throws: a redelivery always names the same order, so that is
  a reused identity, and answering `Ok` would report an order funded when nothing was applied to it.
- **A top-up credited to a provider-held balance is not recovered.** `pushGatewayCredit()` with
  `CreditOrigin::prepaymentFor()` stores the payment, but the saga does not follow
  `billing.balance.gateway_credit_pushed`: the provider, not the core, is authoritative for that credit, and
  taking it back needs an instruction to the provider. Recover it yourself.
- **An episode whose balance is never learned never closes on its own.** Until a linked
  `billing.balance.credited` arrives, a top-up's claim waits, because the credit may be late. Each resolution
  that arrives meanwhile raises `TopUpClaimAwaitingBalanceEscalated`, and later claims queue behind
  it. Credit the top-up with `prepaymentFor()` to let the episode finish.
- **What a customer owes after a chargeback is collected only from new credit, and only by choice.**
  The balance records the part of a top-up's chargeback its card cash could not cover
  (`chargebackOwedIn()`, part of `owedIn()`), and the ledger carries it in `accounts_receivable`. A balance that settles shortfalls from credit
  (`settleShortfallsFromCredit()`) pays it out of the next credit, before any order it could not cover;
  otherwise invoicing it or writing it off is yours. Record debt you collect that way with
  `recordOwedPaidElsewhere()`, and debt you give up with `writeOffOwed()`, before you opt in, or the next
  credit collects it again. Credit already on the balance when the option is turned on is not used. A
  won dispute restores the whole recovery, including what later credit paid towards it, and names what
  was paid elsewhere for you to give back and what was written off apart from it; a partial win is not
  modelled.
- **Only `credit()` settles shortfalls.** A won dispute's restoration, a reversed application and a
  failed withdrawal put credit back on the balance without settling chargeback debt or open claims.
  Credit pushed to a provider-held balance (`pushGatewayCredit()`) settles nothing either: the provider
  is authoritative for it.
- **A shortfall settlement needs the order's correlation.** It is recorded inside the credit's unit of
  work. Add `ShortfallCorrelationMessageDecorator` to the balance's decorator chain, with your
  `OrderCorrelations`, so it carries the order's `correlation_id`; for an order your lookup does not
  know, the fact keeps its own. A settlement that still reaches a process holding no claim raises
  `ShortfallSettlementUnclaimed` rather than vanishing, but nothing allocates it for you, and the order's
  own saga stays open until that settlement reaches it, because the claim's release counted it. See [Integration](integration.md#settling-shortfalls-from-new-credit).
- **Authorizations and direct debits do not release a claim.** Only money the order's own saga follows
  (a one-shot payment, credit applied by hand from any balance, a lender's advance) releases
  it. Call `releaseShortfall()` yourself, with `ShortfallReleaseReason::PaidElsewhere`, when another
  saga's payment pays an order with a claim.
- **A balance opted out mid-draw raises no fallback.** If a balance stops settling shortfalls after the
  saga read it, the balance draws what it holds and releases the claim at once, with the reason
  `opted_out`. The saga does not act on the reason yet, so it asks nobody to pay the rest: the payment
  deadline acts on it.
- **A claim is closed only by an explicit outcome.** An order whose remainder is claimed on the balance
  stays open past its payment deadline while the claim does, and an order you close yourself keeps its
  saga open until you write the claim off. Nothing writes a claim off for you: an arrears policy that
  gives up after a while is yours to run.
- **Credit applied by hand before the draw stops the draw.** While the order's balance draw is still
  owed, credit you apply to the order by hand drops it, as it would release a claim, and the rest is
  collected like any other order's.
- **A restoration settles nothing.** Credit a won dispute gives back is spendable at once, even with
  claims or debt open.
- **One claim per order.** An order released from its claim cannot be claimed again, so a credit
  proposal does not release the claim; only the lender's advance does. Credit that settles the claim
  while a proposal is pending makes the advance an overpayment to give back.
- **Existing credit at opt-in is not swept.** Turning settlement on uses only credit that arrives
  afterwards.
- **No ledger factory for a won dispute.** `billing.payment.dispute_resolved` carries no amount, so nothing
  builds the `chargeback_reversal` transaction that puts the money back. Build it yourself, for the
  amount the scheme returned. See [Payments](guides/payments.md#posting-to-the-ledger).
- **Payout rows for refunds do not match cleanly.** A refund transaction carries the original charge's
  reference, and a settlement line matches by reference, first match wins. A payout row for a refund
  therefore matches nothing (if it uses the provider's refund id) or lands on the charge as an amount
  mismatch (if it uses the charge id). Expect refund rows to surface as discrepancies for a person to
  confirm. See [Settlement](guides/settlement.md).

- **Cancelling a deferred placement leaves deferred revenue overstated.** A credit note always debits
  `credit_notes`, so cancelling a plan booked with `DeferredRevenuePlacementPolicy` keeps the unused part
  in `deferred_revenue` and takes it from income instead. Post the correction yourself with
  `recordEntry()`.
- **A placement reversal spreads over every share.** A reversal states its gross and tax, and the
  placement takes it from every share it has left, a fee included, in proportion. A cancellation whose
  terms return a different split per share (a fee kept, the principal returning its own figure) cannot
  be recorded as that split.
- **A write-off carries no tax relief.** `write_off` reverses no supply, so it carries no tax, and the
  tax booked on a written-off invoice stays owed. Relieve it yourself if your jurisdiction allows.

**Orders and collection**

- **Whole-number quantities only.** `OrderLine::$quantity` is an integer of at least one. Fractional
  usage has to be rated into whole-number lines first.
- **Sagas fund at order level only.** `OrderSettlementProcess` and the other sagas command
  order-level `AllocateFunding`. Splitting a payment across specific lines with
  `allocateAcrossLines()` is something your own code drives. A refund can name the line it reverses,
  but no saga reverses that line's allocation.
- **Mandates belong to a payment, not a customer.** A mandate reference is attached to a single
  direct-debit payment. There is no customer-level mandate lifecycle.
- **A partially refunded order that is charged back is not collected again.** Its settlement process
  closed when it was partially refunded, so after a chargeback takes it back to `partially_paid` no saga
  allocates a later payment to it. Allocate one yourself with `AllocateFunding`, or expire the order.
  If a provider then reverses one of its refunds, the order cannot tell the allocation that came back
  from new funding, so it still counts that refund in `refunded()` and `funded()`, and a later refund of
  the same money is refused.
- **Some follow-up money movements are yours.** No saga reverses a customer-balance application when
  the order it paid is refunded or charged back, and none disposes of an allocation overpayment
  (refund it, or credit it to the balance). See
  [Integration](integration.md#the-handlers-the-sagas-rely-on).
- **`OrderSettlementProcess` checks its payment window late.** It accepts a zero or negative window in
  its constructor and only throws when it first arms a deadline, inside a message handler. Validate the
  window when you build the saga. The other five windowed sagas reject a bad window at construction.
- **Disputes model the money, not the case file.** Claims, resolutions and fees are recorded. Stage
  labels, reason codes, evidence and per-stage deadlines are not.
- **A payment taken while a refund is settling is allocated to the order.** `OrderSettlementProcess`
  follows one-shot payments for a paid order until you mark it refunded. A payment captured after a
  refund's reversal but before you mark the order refunded fills the refund's gap in the allocation.
  Mark the order refunded promptly on `RefundSettled` to close the window.
- **Credit you apply to a paid order yourself is yours to allocate.** Once the order has been paid,
  and after it becomes final, `OrderSettlementProcess` takes on only the answer to its own balance draw: an application for
  exactly the amount it asked for, on the balance it asked. If you apply stored credit to the order
  yourself, for example after a chargeback, command `AllocateFunding` for it. While the order is still
  being collected, the saga does take on any application from the balance it drew on that names the
  order, so do not allocate those by hand. One overlap remains after payment: if the saga's own draw
  was refused and you then apply exactly that amount from the same balance, the saga reads it as its
  draw's answer and allocates it. `OrderSettlementState::$offered` is `Some` while that draw is
  outstanding. An application that settles the saga's own claim on the balance (`settles_shortfall`)
  is taken on whatever phase the order is in, because the credit has already left the balance.
- **Allocation facts share a funding source.** `OrderSettlementProcess` matches facts to its own offers
  by allocation stream and funding source, and stops listening to a source once its offer is explained
  in full. A fact under the same source that lands while the saga's own offer is still unexplained,
  such as credit you allocate by hand from the balance the saga drew on before its own draw's
  allocation is recorded, is counted against that offer, and the saga then stays open. Allocate by hand
  only after the saga's own allocation has been recorded.
- **A fallen-back order does not expire by itself.** The payment deadline is never re-armed once the
  order has been paid. Expire a partially paid order that is never paid again; it cannot be cancelled.
  Cancelling is available only once a full reversal has put the order back to `placed`.
  `OrderSettlementProcess` closes on `billing.order.expired` and `billing.order.cancelled` and stops following
  payments for it.

- **Each line totals exactly quantity times unit amount.** A partial-month seat charge or a sub-penny
  usage rate has to be billed as one unit of the rounded amount, or a unit amount that loses a penny,
  so the quantity and rate are lost from the line.
- **One payment window for every order.** `OrderSettlementProcess` is built with one window, and
  neither the order nor `billing.order.placed` carries payment terms. To give an order longer, suspend
  its settlement.
- **An expired or cancelled order is final.** Its allocation closes, so money that arrives later is
  recorded as an overpayment for you to refund or credit, and the order is never marked paid.
- **An ended order's allocation closes through a saga command.** `OrderSettlementProcess` commands
  `CloseAllocation` on `billing.order.cancelled` or `billing.order.expired`, so money the allocation records
  before that command lands still counts against the ended order. If your `ObligationTargetResolver`
  cannot name the order's allocation when the order ends, the allocation is not closed at all: call
  `close()` on it yourself.
- **A funding source's capacity is checked at allocation time.** `FundingCapacity` validates against
  totals you supply. Two concurrent allocations from one payment can both pass, so serialise them per
  source and read the already-allocated total inside the same lock or transaction.

**Refunds and credit**

- **The refund cap is checked at request time.** `ChargeRefundability` validates against totals you
  supply. Two concurrent requests against one charge can both pass, so serialise refund requests per
  charge and read the already-refunded total inside the same lock or transaction. For a refund, the
  already-refunded total must include every withdrawal of stored balance against the charge that has
  not failed. For a withdrawal it includes refunds only, because the balance adds its own withdrawals.
- **Stored credit never expires.** Promotional credit cannot lapse, and breakage is not recognised.
- **A withdrawal's bank leg follows payout routing.** `balance_payout` moves the money out of gateway
  clearing; the bank account it finally leaves is decided when the gateway nets or pulls the refund back,
  by the routing of that payout. On a segregated chart that is the right account only while all of one
  provider's money is held on one basis.
- **The refund port takes no idempotency key.** `SupportsRefunds::refund()` cannot tell a retry from a
  new refund, so calling it twice for one withdrawal or refund can refund the card twice. Check that a
  withdrawal is still `requested` before calling it, handle a balance's messages one at a time, and look
  an uncertain refund up at the provider rather than retrying it.
- **A reserved withdrawal has no cancel.** The only release is `failWithdrawal()`, which needs a
  `GatewayError`. If the gateway is never called, the reservation stays until you record one.
- **A paid withdrawal cannot be undone.** A provider refund that later turns from succeeded to failed
  cannot be recorded once the withdrawal is paid, and nothing reverses a posted `balance_payout`. A
  gateway `Refund` can be reversed with `reverse()`; a withdrawal cannot.
- **A reversed refund stays in your refunded total until you take it out.** `RefundReversalSettled`
  tells you when; the already-refunded total you supply to `ChargeRefundability` must drop by it.
  Reversing an agency placement's refund, and restoring a line-itemised allocation, are not handled:
  the restoration allocates at order level.
- **A top-up that named no charge cannot be withdrawn.** A withdrawal must name a charge the balance
  was credited from with `CreditOrigin::prepaymentFor($payment, $charge)`. Prepayments credited with
  `CreditOrigin::of(CreditSource::Prepayment)` or `prepaymentFor($payment)` alone, including every one
  recorded before the charge could be named, answer `charge_not_a_top_up`. They can still be spent. The
  core offers no way to attach a charge to a credit already recorded.
- **The charge on a top-up credit is taken on trust.** The balance checks that a withdrawal names a
  charge it was credited from, but not that the charge really captured that money for that customer.
  Credit a top-up from the `billing.payment.captured` you received, with its own `reference`, and credit each
  charge to one balance only: two balances credited from one charge each let it fund their withdrawals.
- **Spending draws on other credit before card cash.** Which part of a balance a spend uses decides how
  much stays withdrawable. The core spends goodwill, refund credits, credit notes and overpayments
  first; it has no setting to spend cash first.
- **Withdrawals go back to the card only.** There is no bank-transfer withdrawal, and a withdrawal stuck
  waiting for the gateway is not chased by any saga.
- **A refund that fails keeps its relief.** A taxed refund records its relief on the original order
  (`billing.order.line_credited`, with `relieved_by` as `{type, id, line}`) when it is requested, so the
  order can refuse it before any money moves. If the gateway then fails the
  refund, the relief stays recorded and the line has that much less left to credit. Tax is never relieved
  twice, but a later credit note for the same part of the line is refused. Nothing in the core releases it.
- **A debit cannot be reversed.** Giving back a debit means crediting the balance, which returns as new
  credit rather than as the card cash the debit drew, so it can no longer be withdrawn.
- **Balance mirror discrepancies reach no saga.** `billing.balance.mirror_discrepancy_detected` is recorded,
  but no shipped process manager reacts to it. Subscribe to it yourself.

**Financing**

- **No credit agreement lifecycle.** The core records a lender's money facts on a lender advance and
  nothing else. There is no proposal, approval, signature, cooling-off window, recourse, arrears,
  default, APR, interest or instalment schedule: your own agreement workflow decides those and turns
  each decision into a lender-advance call. See [Lender finance](guides/financing.md).
- **Settlement is not reconciled per advance.** A `lender_settlement` records what reached your bank
  against the lender as a whole. The core does not match it to the advances it covers, so
  `lender_clearing:{lender}` shows only the overall balance. A `LenderStatement` sets a statement's lines
  against the facts you hand it and flags what differs, but it does not allocate the settlement to
  advances, and a fee or carried balance on a statement is flagged, not booked. See
  [Taking in a lender's statement](guides/financing.md#taking-in-a-lenders-statement).

**Platform shapes**

- **No marketplace primitives.** There are no connected accounts, transfers, platform fees, seller
  balances, reserves or payout holds.
- **One placement per order.** An agency placement is keyed by its order, so sellers who share one
  order cannot each book their share. Use one order per seller.
- **A chargeback cannot be put on a principal.** A chargeback reverses no supply, so it posts to your own
  `chargebacks` even when your terms make the seller or principal bear it.

## Laravel

The Laravel adapter, [`joelbutcher/billing-laravel`](https://github.com/joelbutcher/billing-laravel), is a
separate package in beta, with its own releases. Each `0.N` release of it works with `^0.N` of this package; patch
releases of the two are independent. This package will stay framework-free. See [laravel.md](laravel.md).

## Supported PHP versions

| Package | PHP |
|---|---|
| Betas (`0.x`) | 8.4, 8.5 |

CI runs the suite on both versions.
