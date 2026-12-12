# Glossary

The terms these docs use, each in a line or two, with a link to where it is explained properly. Terms
in *italics* inside a definition have their own entry.

- [Accounts and money](#accounts-and-money)
- [Event sourcing](#event-sourcing)
- [Sagas and the runner](#sagas-and-the-runner)
- [Payments and providers](#payments-and-providers)

---

## Accounts and money

**Additional charge.** A ledger transaction (`additional_charge`) for a further amount a customer owes
outside an order, such as a late fee. It may carry the tax it raises.

**Allocation.** The record that a *funding source* paid (part of) an *obligation*. An order is paid
because enough funding was allocated to it, not because a payment succeeded.
[Concepts](concepts.md#paid-state-comes-from-allocation-not-from-payment)

**Amount due.** What an order owes, fixed when it is placed. Every later check (is it paid? is the
refund too big?) compares against it. [Ordering](guides/ordering.md#placing-an-order)

**Chart of accounts.** The mapping from roles ("revenue", "the receivable", "this gateway's clearing
account") to the account codes your ledger posts to. [Ledger](guides/ledger.md#charts-of-accounts)

**Clawback.** Part of an *advance* going back to the lender while the sale stands, for example after
the customer defaults under recourse. It relieves no tax.
[Lender finance](guides/financing.md#choosing-a-clawback-or-a-refund-to-the-lender)

**Corrective document.** An order that adjusts an earlier commitment rather than starting a new one: an
adjustment, a credit note or a recurring invoice. It may contain credit lines.
[Ordering](guides/ordering.md#corrective-documents-and-credit)

**Customer balance.** Credit a customer holds with you and can spend on future orders.
[Customer balance](guides/customer-balance.md)

**Funding source.** Where money for an order came from: a captured payment, an application of
customer balance, or a lender's advance. One order can have several. [Allocation](guides/allocation.md)

**Journal entry.** A set of debit and credit lines that must balance in each currency. The ledger
refuses one that does not. [Ledger](guides/ledger.md#journal-entries)

**Journal source.** The reference a journal entry is recorded under, such as
`billing.order.placed:order-1`. The ledger records each source once, which stops a handler that runs twice
from posting twice. [Ledger](guides/ledger.md#opening-a-ledger-and-posting)

**Lender advance.** Money a third-party lender paid you for one or more orders, recorded on its own
stream with the commission and the money that goes back to the lender. It has no lifecycle: the credit
agreement behind it is yours and the lender's. [Lender finance](guides/financing.md)

**Contract amendment.** A change to a running agreement part-way through its term (an added seat, a
changed service level). Here it is a corrective order with origin `adjustment`.

**Netting to credit.** When a corrective document's credits outweigh its charges, it is placed at zero
and records `billing.order.netted_to_credit` with the excess, which you book as customer credit.
[Ledger](guides/ledger.md#a-corrective-document-that-nets-to-credit)

**Obligation.** Something owed that funding can be allocated to: an order, or one line of it.
[Allocation](guides/allocation.md)

**`OrderTotals`.** The figures frozen at placement and carried on `billing.order.placed`: the amount due and
the tax inside it, totalled per tax code. The ledger's placement entry is built from them.
[Ordering](guides/ordering.md#placing-an-order)

**Overpayment.** Captured money beyond what an order owed. Allocation records the order's share and
reports the exact excess for you to refund or credit, because the money has already arrived.
[Allocation](guides/allocation.md#dealing-with-an-overpayment)

**Placement entry.** The journal entry booked when an order is placed: the receivable against revenue
and tax liability. A *placement policy* decides its shape. [Ledger](guides/ledger.md#placement-policies)

**Price reduction.** A ledger transaction (`price_reduction`) that lowers an unpaid receivable because
the price was overstated. It may carry the tax it relieves, unlike a write-off.

**Proration.** Charging or crediting for part of a billing period, for example when a subscription
changes plan mid-cycle. You calculate it; the order carries it as a credit line.

**Refund to lender.** Money that goes back to the lender because the sale it paid for was undone, such
as a withdrawal inside a cooling-off period. It relieves the tax you state.
[Lender finance](guides/financing.md#choosing-a-clawback-or-a-refund-to-the-lender)

**Settlement.** A provider's payout report, reconciled line by line against the transactions your
ledger already knows about. [Settlement](guides/settlement.md)

**Transaction (ledger).** A typed money movement (`charge`, `refund`, `fee`, ...) that a posting policy
turns into a journal entry. [Transaction types](reference/transaction-types.md)

## Event sourcing

**Aggregate.** One consistency boundary, such as one order or one payment. Its command methods check
whether a change is allowed and record events; its state is whatever replaying those events produces.
[Concepts](concepts.md#events-are-the-record)

**Bounded context.** One area of the domain with its own model and language: Ordering, Payments,
Allocation and so on. This package has nine. [Concepts](concepts.md#the-nine-contexts)

**Command (DTO).** A small object describing an instruction, such as `AllocateFunding`. Sagas emit
them, and your handler turns each one into an aggregate call.
[Integration](integration.md#the-commands-sagas-emit)

**Decorator (message decorator).** An EventSauce class that adds headers to every message as it is
recorded. The package needs several in one chain. [Integration](integration.md#the-decorator-chain)

**Event.** A fact an aggregate recorded, such as `billing.order.placed`. Events are never edited or deleted;
mistakes are corrected with new events. [Event names](reference/event-names.md)

**Event store.** Where recorded events are kept. In EventSauce terms, a `MessageRepository`; you choose
the implementation. [Integration](integration.md#from-in-memory-to-durable)

**Inflector (class-name inflector).** The EventSauce object that turns a PHP class into the permanent
name stored with a message, and back. [Integration](integration.md#the-class-name-inflector)

**Message and headers.** EventSauce wraps each event in a message with headers: event id, time of
recording, `tenant_id`, `correlation_id` and so on. The package reads routing information from headers,
never from payloads. [Concepts](concepts.md#tenancy-and-other-message-headers)

**Outbox.** A table written in the same transaction as your state, from which a relay later delivers
messages or effects. It stops a crash between "saved" and "delivered" from losing work.
[Integration](integration.md#from-in-memory-to-durable)

**Permanent identifier.** A string written into stored data, such as an event name, that must never
change meaning. [Concepts](concepts.md#permanent-identifiers)

**Policy.** A pure, static function in `Core` that holds a business rule. Aggregates ask a policy
before they record anything. [Concepts](concepts.md#aggregates-guard-policies-decide)

**Port.** An interface the core declares and your application implements, such as `IdGenerator` or
`ProcessStateStore`. [Integration](integration.md#ports-at-a-glance)

**Projection (read model).** A table or view you build from the event stream to answer questions:
what an order still owes, a customer's available credit. The core ships none.
[Integration](integration.md#projections)

**Tenant.** The business that owns a message, in an application that runs billing for several. It
travels only in the `tenant_id` header. [Concepts](concepts.md#tenancy-and-other-message-headers)

## Sagas and the runner

**Causation id.** A header linking an event to the saga command that caused it, so a saga can tell its
own results from coincidences. [Concepts](concepts.md#causation)

**Correlation id.** A header naming the workflow (say, one checkout) a message belongs to. Every saga
finds its messages by it. [Integration](integration.md#the-decorator-chain)

**Deadline.** A timer a saga asks for. You schedule it, and when it fires you deliver a `DeadlineFired`
message back to the same saga. [Integration](integration.md#deadlinescheduler)

**Effect.** One thing a saga decided should happen: a command, a deadline to schedule or cancel, or a
notification. A saga returns them as an ordered list (a `ProcessReaction`).
[Integration](integration.md#applying-effects)

**`EffectKey`.** A stable key on each effect, the same every time the same message is handled, so your
applier can skip effects it already applied. [Integration](integration.md#processstatestore)

**Facts.** Read-side figures a saga needs before it can decide, such as what an order still owes. The
saga asks; your runner answers from projections. [Integration](integration.md#resolving-facts)

**Notification.** A business fact a saga raises for your application, such as `RefundSettled` or
`FallbackPaymentMethodRequested`. [Sagas](reference/sagas.md)

**Process manager (saga).** A pure decision function that follows one flow across contexts (settling an
order, handling a chargeback) and returns effects. It never touches a repository, gateway or clock.
[Concepts](concepts.md#process-managers-decide-you-act)

**`ProcessType`.** The permanent name of a kind of saga, such as `order_settlement`. Saga state is
stored under it. [Sagas](reference/sagas.md)

**Runner (process runner).** The loop you write that routes each message to the sagas that care, loads
their state, resolves facts, calls them and saves the result. [Integration](integration.md#the-process-runner)

## Payments and providers

**Capability.** A narrow interface describing one thing a provider can do, such as
`SupportsInstantCharge`. The core asks for capabilities, never for a provider by name.
[Concepts](concepts.md#a-gateway-acknowledgement-is-not-money)

**Chargeback (dispute).** The customer's bank reversing a card payment. The allocation from that
payment is reversed and the order falls back to partially paid or unpaid.
[Payments](guides/payments.md#disputes-and-chargebacks)

**Gateway acknowledgement (ack).** The provider saying it accepted an instruction and giving you a
reference. It is not money; the outcome arrives later by webhook.
[Concepts](concepts.md#a-gateway-acknowledgement-is-not-money)

**Idempotency key.** A key that makes a repeated request harmless: the second attempt is recognised
and ignored. [Integration](integration.md#idempotencyguard)

**Webhook translator.** Your class that turns a provider's webhook into core commands. It is the only
place a provider's payload shape appears. [Integration](integration.md#translating-webhooks)
