# Event names

Every event the core records is stored under a short, readable name such as `billing.order.placed`.
That name is what goes into your event store, not the PHP class name. Every name starts with
`billing.`, so the core's events never collide with your own in a shared event store. This page
lists all 93 of them, grouped by bounded context.

**These names are frozen from `v0.1.0`.** They are storage identifiers: once a stream holds
`billing.payment.captured`, every future version of the package has to read it back as the same event.
A PHP class may be renamed or moved, but its serialized name never changes, and a name is never
reused for a different event. When an event needs to mean something new, the package adds a new
event under a new name. See [Stability](../stability.md) for the full list of what is frozen.

The table on this page is checked by a test against the registered names, so it cannot drift from
the code.

## Wiring the names into EventSauce

Each context ships a `{Context}EventNames` class with a `MAP` constant (event class to serialized
name). You rarely need them one by one: `BillingClassNames::inflector()` builds the one inflector that
names every event, together with the aggregate-id types and aggregate roots listed in
[Class names](class-names.md):

```php
use JoelButcher\Billing\Infra\Shared\BillingClassNames;

$inflector = BillingClassNames::inflector();
```

Pass that one inflector to `DefaultHeadersDecorator`, to your message serializer and to every
repository. [Integration § The class-name inflector](../integration.md#the-class-name-inflector)
explains why.

To work with the event names alone, `EventNames::merge()` combines the nine maps into one array:

```php
use JoelButcher\Billing\Core\Allocation\AllocationEventNames;
use JoelButcher\Billing\Core\CustomerBalance\CustomerBalanceEventNames;
use JoelButcher\Billing\Core\Financing\LenderAdvanceEventNames;
use JoelButcher\Billing\Core\Financing\LenderStatementEventNames;
use JoelButcher\Billing\Core\Ledger\LedgerEventNames;
use JoelButcher\Billing\Core\Ordering\OrderingEventNames;
use JoelButcher\Billing\Core\Payments\PaymentsEventNames;
use JoelButcher\Billing\Core\Refunds\RefundsEventNames;
use JoelButcher\Billing\Core\Settlement\SettlementEventNames;
use JoelButcher\Billing\Core\Shared\EventNames;

$eventNames = EventNames::merge(
    OrderingEventNames::MAP,
    PaymentsEventNames::MAP,
    RefundsEventNames::MAP,
    AllocationEventNames::MAP,
    CustomerBalanceEventNames::MAP,
    LedgerEventNames::MAP,
    LenderAdvanceEventNames::MAP,
    LenderStatementEventNames::MAP,
    SettlementEventNames::MAP,
);
```

Do not hand a serializer the event names alone (for example an inflector built from
`EventNames::merge(...)` and nothing else). `ConstructingMessageSerializer` also writes the
aggregate-id type, and an inflector that cannot name `OrderId` throws `UnableToInflectClassName` on the
first message. And do not leave the inflector out: EventSauce then falls back to deriving names from
the PHP class, so your stored events end up keyed to PHP namespaces rather than to the names below, and
renaming a class makes old events unreadable.

`EventNames::merge()` throws `InvalidArgumentException` when two maps claim the same name or the same
class, or when a name does not follow the `billing.{aggregate}.{event}` pattern. That is a wiring
mistake, so it fails as soon as you build the map.

The Process context has no events of its own. Sagas emit commands, deadlines and notifications
instead, and those are listed in [Sagas](sagas.md).

## Ordering

Classes live in `JoelButcher\Billing\Core\Ordering\Event`. Recorded by `Order`.
See the [Ordering guide](../guides/ordering.md).

| Name | Class | When it is recorded |
|---|---|---|
| `billing.order.drafted` | `OrderDrafted` | `Order::draft()` opens the order for a customer, fixing its origin and currency. |
| `billing.order.line_added` | `OrderLineAdded` | `addLine()` adds a priced line to a drafted order. |
| `billing.order.credit_line_added` | `OrderCreditLineAdded` | `creditLine()` adds a line to a drafted corrective document that credits a line from an earlier order. |
| `billing.order.line_removed` | `OrderLineRemoved` | `removeLine()` removes a line from a drafted order. |
| `billing.order.line_adjusted` | `OrderLineAdjusted` | `adjustLine()` replaces a drafted line in place, keeping its line id. |
| `billing.order.discount_applied` | `OrderDiscountApplied` | `applyDiscount()` adds a discount snapshot to a drafted order. |
| `billing.order.placed` | `OrderPlaced` | `place()` freezes pricing. Carries the full `OrderTotals`, including the amount due and tax per code. |
| `billing.order.netted_to_credit` | `OrderNettedToCredit` | Recorded straight after `billing.order.placed` when a corrective document's credits exceed its charges, so the customer is owed money. Nothing in the core consumes it: you decide how to give the credit back. |
| `billing.order.payment_deadline_set` | `OrderPaymentDeadlineSet` | `setPaymentDeadline()`, normally commanded by the order settlement saga at placement or on resume. |
| `billing.order.expired` | `OrderExpired` | `expire()` when a placed order misses its payment deadline before being funded. |
| `billing.order.settlement_suspended` | `OrderSettlementSuspended` | `suspendSettlement()` when you pause collection, for example while a lender considers finance for the order. The order settlement saga stands the payment deadline down. |
| `billing.order.settlement_resumed` | `OrderSettlementResumed` | `resumeSettlement()` when you pick collection up again, for example after the lender declines. The order settlement saga re-arms the payment deadline from this moment. |
| `billing.order.cancelled` | `OrderCancelled` | `cancel()` from drafted, or from placed with nothing captured. |
| `billing.order.marked_partially_paid` | `OrderMarkedPartiallyPaid` | `markPartiallyPaid()`, called by your handler when some but not all of the amount due is allocated. |
| `billing.order.marked_paid` | `OrderMarkedPaid` | `markPaid()`, called by your handler when the allocation covers the amount due. |
| `billing.order.marked_partially_refunded` | `OrderMarkedPartiallyRefunded` | `markPartiallyRefunded()` after part of the order's funding is reversed for a refund. |
| `billing.order.marked_refunded` | `OrderMarkedRefunded` | `markRefunded()` after the order is fully refunded. |
| `billing.order.marked_unpaid` | `OrderMarkedUnpaid` | `markUnpaid()` when every allocation to the order has been reversed and nothing is funded any more. |
| `billing.order.completed` | `OrderCompleted` | `complete()`, the optional fulfilment confirmation on a paid order. |
| `billing.order.line_credited` | `OrderLineCredited` | `recordLineCredit()` on the original order records that a credit note or a taxed refund relieves part of one of its lines. Carries `line_id`, the `net` and `taxes` relieved, and `relieved_by` as `{type, id, line}`: `type` is `credit_note` or `refund`, `id` the note's order id or the refund id, and `line` the note's own credit line or, for a refund, the line it relieves. `relieved_by` identifies the relief, so a redelivered one records nothing. For a refund it is recorded when the refund is requested and kept if the refund fails: it reserves the relief, and the tax is relieved only when the refund succeeds. |

## Payments

Classes live in `JoelButcher\Billing\Core\Payments\Event`. Recorded by `Payment`.
The two `billing.payment.mandate_*` events record the payment's mandate. See the [Payments guide](../guides/payments.md).

| Name | Class | When it is recorded |
|---|---|---|
| `billing.payment.initiated` | `PaymentInitiated` | `Payment::initiate()` opens one payment attempt through one provider, with its method family and the order it funds, if any. |
| `billing.payment.network_transaction_recorded` | `PaymentNetworkTransactionRecorded` | `recordNetworkTransaction()` stores the card network's transaction id, which later merchant-initiated charges must reference. Moves no state. |
| `billing.payment.action_required` | `PaymentActionRequired` | `requireAction()` when the provider needs the payer to act first, such as a 3-D Secure challenge or a redirect. |
| `billing.payment.authorized` | `PaymentAuthorized` | `authorize()` records an authorization hold, with its `AuthorizationTerms`. |
| `billing.payment.authorization_incremented` | `PaymentAuthorizationIncremented` | `incrementAuthorization()` raises the hold by an additional amount. |
| `billing.payment.authorization_reversed` | `PaymentAuthorizationReversed` | `reverseAuthorization()` hands back part of the undrawn hold without ending the attempt. |
| `billing.payment.capture_requested` | `PaymentCaptureRequested` | `requestCapture()` records the instruction to capture. The capture itself arrives later as `billing.payment.captured`. |
| `billing.payment.captured` | `PaymentCaptured` | `capture()` when the provider confirms money was taken (instant, recurring and auth/capture families). Carries the provider's event id so a redelivered webhook is ignored. |
| `billing.payment.submitted` | `PaymentSubmitted` | `submit()` when a direct debit collection has been sent to the scheme. |
| `billing.payment.confirmed` | `PaymentConfirmed` | `confirm()` when the scheme confirms a direct debit collection, usually days after submission. |
| `billing.payment.failed` | `PaymentFailed` | `fail()` when the attempt is declined or rejected. A decline is a recorded outcome, not an exception. |
| `billing.payment.voided` | `PaymentVoided` | `void()` releases the whole authorization hold and ends the attempt. |
| `billing.payment.authorization_expired` | `PaymentAuthorizationExpired` | `expireAuthorization()` when the hold lapses, normally commanded by the auth/capture saga. |
| `billing.payment.disputed` | `PaymentDisputed` | `dispute()` when the scheme takes money back: a card chargeback or a direct debit indemnity claim. |
| `billing.payment.dispute_resolved` | `PaymentDisputeResolved` | `resolveDispute()` with a `DisputeOutcome` of won or lost. |
| `billing.payment.dispute_fee_charged` | `PaymentDisputeFeeCharged` | `chargeDisputeFee()` records the scheme's dispute fee, charged whether the dispute is won or lost. Moves no state. |
| `billing.payment.mandate_reference_attached` | `MandateReferenceAttached` | `attachMandateReference()` stores the mandate reference a direct debit collects under. |
| `billing.payment.mandate_revoked` | `MandateRevoked` | `revokeMandate()` when the held mandate is revoked. |

## Refunds

Classes live in `JoelButcher\Billing\Core\Refunds\Event`. Recorded by the `Infra\Refunds\Refund` aggregate.
See the [Refunds guide](../guides/refunds.md).

| Name | Class | When it is recorded |
|---|---|---|
| `billing.refund.requested` | `RefundRequested` | `Refund::request()` once the amount passes the charge's cumulative refund cap. Records the destination (gateway or customer balance) and, optionally, the order line being refunded and the tax stated inside the amount (`taxes`, absent on older payloads). |
| `billing.refund.submitted_to_gateway` | `RefundSubmittedToGateway` | `submitToGateway()` when the provider acknowledges the refund instruction and issues its reference, or `succeedFromGateway()` from `requested` when the provider reports success before any acknowledgement was recorded. |
| `billing.refund.succeeded` | `RefundSucceeded` | `succeed()` or `succeedFromGateway()` when the money has gone back to the payer. The only refund outcome that produces a ledger transaction. |
| `billing.refund.failed` | `RefundFailed` | `fail()` when the provider declines or cannot process the refund. No money moves. |
| `billing.refund.reversed` | `RefundReversed` | `reverse()` when the provider fails a gateway refund it had reported as succeeded. The money is back with the merchant; produces a `refund_reversal` transaction. Keys `transaction_id`, `error`, `reversed_at`. |

## Allocation

Classes live in `JoelButcher\Billing\Core\Allocation\Event`. Recorded by `Allocation`.
See the [Allocation guide](../guides/allocation.md).

| Name | Class | When it is recorded |
|---|---|---|
| `billing.allocation.opened` | `AllocationOpened` | `Allocation::open()` starts tracking an order's obligation total and any per-line caps. |
| `billing.allocation.recorded` | `AllocationRecorded` | `allocate()` or `allocateAcrossLines()` applies funding from one source to the order or one of its lines. |
| `billing.allocation.reversed` | `AllocationReversed` | `reverse()` undoes part of one source's allocation, after a refund, chargeback, clawback or refund to the lender. |
| `billing.allocation.overpayment_detected` | `AllocationOverpaymentDetected` | `allocate()` or `allocateAcrossLines()` when a source offered more than the obligation could absorb. Carries the exact excess for you to refund or credit to the customer's balance. |
| `billing.allocation.closed` | `AllocationClosed` | `close()` when the order is cancelled or expires. Every later offer is recorded whole as an overpayment. Empty payload. |

## Customer balance

Classes live in `JoelButcher\Billing\Core\CustomerBalance\Event`. Recorded by
`CustomerBalance`. `open()` records nothing: a balance stream begins with its first
event. See the [Customer balance guide](../guides/customer-balance.md).

| Name | Class | When it is recorded |
|---|---|---|
| `billing.balance.credited` | `BalanceCredited` | `credit()` adds money to the balance, with a `CreditOrigin` saying why. A card top-up names its `payment`, the `charge` that captured it, and the `capture` (the gateway event id) that reported it. Credits stored before `charge` or `capture` existed lack that key and decode as naming none. |
| `billing.balance.debited` | `BalanceDebited` | `debit()` takes money off the balance for a reason other than paying an order. `debitFor()` records it too, naming the charge it settled under `charge`. |
| `billing.balance.applied_to_order` | `BalanceAppliedToOrder` | `applyToOrder()` spends stored credit on an order. `recordShortfall()` and `credit()` record it too, with `settles_shortfall` true, when the balance pays towards an order's claim, named `shortfall:{order id}:{n}` for the claim's nth payment. The order settlement saga turns either into an allocation. Carries `application`, the identity the application was named by, or `null`; the `shortfall:` prefix is reserved for settlements. Payloads stored before `application` or `settles_shortfall` existed lack that key and decode as naming none and as false. |
| `billing.balance.application_reversed` | `BalanceApplicationReversed` | `reverseApplication()` restores credit that had been applied to an order. |
| `billing.balance.gateway_credit_pushed` | `BalanceGatewayCreditPushed` | `pushGatewayCredit()` records credit pushed to a balance the payment provider holds, with the same `CreditOrigin` keys as `billing.balance.credited`. A card top-up names its `charge` and `capture`; payloads stored before either existed lack that key and decode as naming none. |
| `billing.balance.gateway_application_ingested` | `BalanceGatewayApplicationIngested` | `ingestGatewayApplication()` records that the provider applied its held balance to an invoice. Always recorded, because the provider is authoritative. |
| `billing.balance.mirror_discrepancy_detected` | `BalanceMirrorDiscrepancyDetected` | `ingestGatewayApplication()` or `reconcileMirror()` when the provider's balance and the local mirror disagree. No saga consumes it, so route it to someone yourself. |
| `billing.balance.withdrawal_requested` | `BalanceWithdrawalRequested` | `requestWithdrawal()` reserves unused balance to pay back through the top-up `charge`. Ask the gateway for the refund when you see it. |
| `billing.balance.withdrawal_submitted` | `BalanceWithdrawalSubmitted` | `submitWithdrawal()` records the gateway's acknowledgement and its `gateway_ref`. |
| `billing.balance.withdrawal_paid` | `BalanceWithdrawalPaid` | `markWithdrawalPaid()` records the gateway's confirmation. Post the `balance_payout` recorded under `transaction`. |
| `billing.balance.withdrawal_failed` | `BalanceWithdrawalFailed` | `failWithdrawal()` records the gateway's `error` and puts the reserved money back. Nothing is posted. |
| `billing.balance.chargeback_recovered` | `BalanceChargebackRecovered` | `recoverChargeback()`, commanded by the top-up chargeback saga when a top-up is charged back. Splits the claim into what the balance gave up and what the customer still owes. At most once per payment and dispute. |
| `billing.balance.chargeback_recovery_restored` | `BalanceChargebackRecoveryRestored` | `restoreChargebackRecovery()`, commanded by the same saga when that dispute is won. Gives back what was recovered, and what later credit paid towards the debt, and clears what is still owed. Names under `paid_elsewhere` what the customer paid towards the debt outside the balance, for you to give back, and under `written_off` what you gave up on, which goes back to nobody; payloads stored before either key existed decode them as zero. At most once per recovery. |
| `billing.balance.chargeback_owed_settled` | `BalanceChargebackOwedSettled` | `credit()`, while the balance settles shortfalls from credit, pays `amount` of what a recovery (named by `payment` and `dispute`) left owed. Recorded in the same write as the credit, oldest recovery first. Post it as a `balance_debit`. |
| `billing.balance.chargeback_owed_paid_elsewhere` | `BalanceChargebackOwedPaidElsewhere` | `recordOwedPaidElsewhere()`: the customer paid `amount` of what a recovery (named by `payment` and `dispute`) left owed outside the balance, held under `reference` (the invoice or receipt), so it is owed no longer and no credit settles it again. Recorded once per recovery and reference. Moves no money on the balance. |
| `billing.balance.chargeback_owed_written_off` | `BalanceChargebackOwedWrittenOff` | `writeOffOwed()`: you gave up `amount` of what a recovery (named by `payment` and `dispute`) left owed, held under `reference` (the write-off), so it is owed no longer and no credit settles it again. Recorded once per recovery and reference. Moves no money on the balance. |
| `billing.balance.shortfall_settlement_enabled` | `BalanceShortfallSettlementEnabled` | `settleShortfallsFromCredit()`: from now on new credit pays chargeback debt and open claims before it is spendable. No payload. |
| `billing.balance.shortfall_settlement_disabled` | `BalanceShortfallSettlementDisabled` | `stopSettlingShortfallsFromCredit()`: new credit is spendable at once again. No payload. |
| `billing.balance.shortfall_recorded` | `BalanceShortfallRecorded` | `recordShortfall()`, commanded by the order settlement saga as its draw on a balance that settles shortfalls: a claim of `amount` against `order_id`, numbered by `sequence` (from 1) in the order claims are paid. What the balance holds pays it at once, in the same write. One per order. |
| `billing.balance.shortfall_released` | `BalanceShortfallReleased` | `releaseShortfall()`: closes a claim, giving up `outstanding`, what was still owed on it (zero when it was all settled), and naming under `settled` everything that settled it. `reason` is why: `paid_elsewhere`, `superseded`, `opted_out` (a balance that does not settle shortfalls releases at once) or `order_final`. Always recorded for a claim not yet closed. Moves no money, and leaves the order's receivable as it was. |
| `billing.balance.shortfall_written_off` | `BalanceShortfallWrittenOff` | `writeOffShortfall()`: closes an open claim because you gave up the receivable it was settling, with `outstanding`, `settled` and the write-off's `reference`. Recorded in place of a release; a second write-off under the same reference records nothing. Moves no money and posts nothing: post the loss as a `write_off` against the order. |

## Ledger

Classes live in `JoelButcher\Billing\Core\Ledger\Events` (note the plural). Recorded by
`Ledger`, except the two `billing.agency_placement.*` events, which `AgencyPlacement`
records on one stream per agency placement, and the two `billing.principal_terms.*` events, which
`PrincipalTerms` records on one stream per principal. See the [Ledger guide](../guides/ledger.md) and
[Transaction types](transaction-types.md).

| Name | Class | When it is recorded |
|---|---|---|
| `billing.ledger.transaction_recorded` | `TransactionRecorded` | `recordTransaction()` records a money-movement fact (a charge, refund, fee and so on). Its transaction type is stored by wire name. |
| `billing.ledger.account_opened` | `AccountOpened` | Recorded once per account, the first time a posted journal entry touches it. |
| `billing.ledger.journal_entry_posted` | `JournalEntryPosted` | `recordTransaction()` or `recordEntry()` posts a balanced journal entry. |
| `billing.ledger.accounting_period_closed` | `AccountingPeriodClosed` | `closePeriod()` signs off a period. Nothing dated before it is accepted afterwards. |
| `billing.agency_placement.booked` | `AgencyPlacementBooked` | `book()` opens a placement's stream with what was collected: the onward share, fee, commission and tax by code. |
| `billing.agency_placement.reversed` | `AgencyPlacementReversed` | `reverse()` records how much of the placement a credit note or refund gives back, account by account. Not recorded for a refusal or a transaction already reversed. |
| `billing.principal_terms.tax_pass_through_elected` | `TaxPassThroughElected` | `electTaxPassThrough()` records that the principal settles a tax code itself from an instant on. Not recorded for the same election delivered again. |
| `billing.principal_terms.tax_pass_through_revoked` | `TaxPassThroughRevoked` | `revokeTaxPassThrough()` records that the agent settles a tax code again from an instant on. Not recorded for the same revocation delivered again. |

Either `billing.principal_terms.*` event may share its instant with an earlier one for the same code, when it
replaced a change that had not yet taken effect. **The one recorded later wins**: from that instant the
code is settled as the later event says. Read a terms stream in recorded order and let a later change at
the same instant overwrite an earlier one.

## Financing

Classes live in `JoelButcher\Billing\Core\Financing\Event`. Recorded by the `Infra\Financing\LenderAdvance` aggregate,
one stream per advance. See the [Lender finance guide](../guides/financing.md). Every amount is the
lender's figure, and every reference must name the advance's lender. The three events that give money
back to the lender carry the advance's orders, so the saga reversing the allocation needs nothing else.

| Name | Class | When it is recorded |
|---|---|---|
| `billing.lender_advance.funded` | `LenderAdvanceFunded` | `LenderAdvance::fund()` opens the advance with the lender, the orders it pays for, the amount and the lender's reference. The lender advance saga shares it across the orders. |
| `billing.lender_advance.commission_recorded` | `LenderAdvanceCommissionRecorded` | `recordCommission()` records the commission the lender states it pays. |
| `billing.lender_advance.commission_clawback_recorded` | `LenderAdvanceCommissionClawbackRecorded` | `recordCommissionClawback()` records commission the lender takes back. Never more than the commission recorded. |
| `billing.lender_advance.clawback_recorded` | `LenderAdvanceClawbackRecorded` | `recordClawback()` when the lender takes back part of the advance and the sale stands. |
| `billing.lender_advance.refunded_to_lender` | `LenderAdvanceRefundedToLender` | `refundToLender()` when the sale is undone and the money goes back to the lender, with the tax you state. |
| `billing.lender_advance.ended_early` | `LenderAdvanceEndedEarly` | `endEarly()` when the lender ends the agreement early and takes back one figure: the part that undoes the sale, with the tax you state, and the part the customer owes again. It carries both transaction ids and the `EndingReason`. |

Clawbacks, refunds to the lender and early endings together never exceed the advance.

## Lender statement

Classes live in `JoelButcher\Billing\Core\Financing\Event`. Recorded by the `LenderStatement` aggregate, one
stream per lender statement. A line is the lender's one figure for a lender resource, signed from the
business's side: positive when the lender pays the business, negative when the business owes the lender.

| Name | Class | When it is recorded |
|---|---|---|
| `billing.lender_statement.ingested` | `LenderStatementIngested` | First event of every statement. Snapshots the whole translated statement as the lender stated it: its reference, the net, the issue instant and every line. A statement may list no lines. |
| `billing.lender_statement.line_matched` | `LenderStatementLineMatched` | One per statement line whose figure agrees with the lender transactions the ledger already holds under its reference id, signed from the business's side. A line whose amount differs from those transactions is not matched: it raises `billing.lender_statement.discrepancy_detected` with kind `amount_mismatch` instead. |
| `billing.lender_statement.discrepancy_detected` | `LenderStatementDiscrepancyDetected` | One per disagreement between the statement and the ledger: a line no known transaction accounts for, a line stating a different amount than the ledger recorded, or a net its own lines do not add up to. Raised for a person to look at, never resolved automatically. |
| `billing.lender_statement.net_recorded` | `LenderStatementNetRecorded` | The declared net, as a `lender_settlement` transaction when the lender pays the business or a `lender_payment` when the business pays the lender, provenanced `lender_statement`. Recorded whenever the net is non-zero, even when reconciliation disagrees. |
| `billing.lender_statement.netted_to_zero` | `LenderStatementNettedToZero` | The statement declared a net of exactly zero, so no money moved and no transaction is booked. No payload. |

## Settlement

Classes live in `JoelButcher\Billing\Core\Settlement\Event`. All five are recorded by the single
call `Settlement::ingest()`. See the [Settlement guide](../guides/settlement.md).

| Name | Class | When it is recorded |
|---|---|---|
| `billing.settlement.report_ingested` | `SettlementReportIngested` | First event of every settlement. Snapshots the whole provider report as received. |
| `billing.settlement.line_matched` | `SettlementLineMatched` | One per report line that matches a known transaction. |
| `billing.settlement.fee_recorded` | `SettlementFeeRecorded` | One per matched line with a non-zero fee, carrying a `fee` transaction (or a `fee_reversal` when the provider handed a fee back). |
| `billing.settlement.payout_recorded` | `SettlementPayoutRecorded` | The declared payout, as a `payout` transaction (or a `payout_reversal` for a negative payout). Recorded whenever the payout is non-zero, even when reconciliation disagrees. |
| `billing.settlement.discrepancy_detected` | `SettlementDiscrepancyDetected` | One per disagreement between the report and the ledger. Raised for a person to look at, never resolved automatically. |
