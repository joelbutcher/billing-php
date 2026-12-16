# Documentation

## Start here

1. **[Getting started](getting-started.md)**: take one order from draft to paid to journal entry, with
   no framework and no database.
2. **[Concepts](concepts.md)**: the handful of rules that shape every integration. Read this before you
   design anything.
3. **The guide for the context you need**, from the list below.
4. **[Integration](integration.md)**: everything a production integration has to implement and wire.

## Learn

- [Getting started](getting-started.md): a ten-minute walk through the core, built from a runnable
  example.
- [Concepts](concepts.md): contexts, events, allocation-driven paid state, sagas, values versus
  exceptions, tenancy and permanent identifiers.
- [Glossary](glossary.md): every term these docs use, in a line or two, linked to where it is
  explained.

## Guides

- [Ordering](guides/ordering.md): drafting, pricing, placing, corrective documents and paid or refunded
  state.
- [Payments](guides/payments.md): instant, authorize-then-capture, direct debit and recurring payments,
  plus disputes.
- [Refunds](guides/refunds.md): requesting, submitting and settling a refund, and what the refund cap
  guarantees.
- [Allocation](guides/allocation.md): matching funding to obligations, overpayment and reversal.
- [Customer balance](guides/customer-balance.md): stored credit, balance-first collection and the
  gateway mirror.
- [Ledger](guides/ledger.md): double-entry posting, charts of accounts, placement, tax and accounting
  periods.
- [Lender finance](guides/financing.md): advances, commission and returns when a third-party lender
  pays for an order.
- [Settlement](guides/settlement.md): reconciling a provider payout report against the ledger.
- [Discounts and gift cards](guides/discounts-and-gift-cards.md): modelling promotions, gift cards and
  store credit on top of the core, with deterministic discount allocation and refunds by instrument.
- [Process managers](guides/process-managers.md): what each of the nine sagas does and what it needs
  from you.

## Build

- [Integration](integration.md): ports, repositories, the saga runner, facts, effects, gateways and
  webhooks.
- [Extending](extending.md): your own sagas, gateway adapters, charts of accounts and posting policies.
- [Testing](testing.md): the shipped fakes and the aggregate scenario DSL.
- [Laravel](laravel.md): the Laravel adapter, and wiring the core into Laravel yourself.

## Reference

- [Event names](reference/event-names.md): every serialized event name, by context.
- [Class names](reference/class-names.md): the stored names of the aggregate-root id types and
  aggregate roots.
- [Transaction types](reference/transaction-types.md): every ledger transaction type and its wire name.
- [Sagas](reference/sagas.md): each process manager's `ProcessType`, configuration, inputs and
  outputs.
- [Stability](stability.md): what is frozen from `v0.1.0`, what may still change, and known limitations.

## Examples

- [Examples](../examples/README.md): runnable scripts, each executed by the test suite so it stays
  correct.

## Contribute

- [Contributing](contributing.md): setup, commands, quality gates and the rules for changing the core.
