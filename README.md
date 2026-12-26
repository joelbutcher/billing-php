<h1>
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="art/logo-dark.svg">
    <img src="art/logo-light.svg" alt="Billing PHP" height="64">
  </picture>
</h1>

![Status: public beta](https://img.shields.io/badge/status-public%20beta-orange)

An event-sourced billing and payment core for PHP 8.4 and 8.5. It handles the money side of a
commercial system: orders, payments, refunds, allocating funds to what they pay for, customer
credit, a double-entry ledger, point-of-sale finance and payout reconciliation. These are split into
nine bounded contexts. It ships no HTTP layer, no database, no queue and no framework. You plug those
in through a small set of interfaces (ports), and the core makes the decisions.

The core provides financial primitives and invariants; commercial policy stays with you. See the
[design principles](docs/concepts.md#design-principles).

> **Public beta.** The betas freeze what this package writes into your storage, and the PHP API
> may still change until `v1.0.0`. See [Public beta](#public-beta) for what that means for you.

---

## Public beta

The betas are for real integrations, with one caveat on the PHP API. They are numbered as `0.x`
minor releases: `v0.1.0` is the first beta, `v0.2.0` the second. Install the latest beta from Packagist
as shown in [Install](#install).

- **What you store is stable.** Event names and payloads, stored class names, transaction-type wire
  names, saga type names and the meaning of saga state are frozen, as listed in
  [Stability](docs/stability.md). Events you store on a beta still read back on every later release.
- **The PHP API may still change during the betas.** Class names, method signatures, ports and command
  DTOs can break between betas, and each break comes with an upgrade note in the release notes and the
  [changelog](CHANGELOG.md). From `v1.0.0` the PHP API follows semantic versioning.

Known gaps you should plan around:

- **Credit already on a balance is not swept against what the customer owes.** A balance that settles
  shortfalls from credit pays debt out of the *next* credit only. Credit already on the balance when you
  turn the option on is not used, so collect that debt yourself.
- **Nothing settles `tax_liability:{code}`.** There is no transaction type for paying the tax you
  collected to the authority; record that payment yourself.

[Stability](docs/stability.md#known-limitations) lists every other deliberate boundary.

## Is it a fit?

**It is built for** teams who want a money core they can audit and embed in their own application,
rather than handing billing to a hosted service:

- checkout and order payment, by card, authorize-then-capture or direct debit
- subscription invoicing, with proration credits and stored customer credit
- agency models where you collect for a principal, including contract amendments and commission
- point-of-sale finance arranged through a third-party lender
- multi-tenant platforms that run billing for many businesses from one deployment

**It is not**

- **a replacement for a hosted billing product.** It has no plans, catalogue, dunning emails or
  customer portal. It records and decides the money facts behind them.
- **a persistence layer.** There are no migrations or models. You supply the event store, the saga
  state store and every read model.
- **a gateway SDK.** No payment provider or lender client ships here. You write an adapter for each
  capability your flows need.
- **a read model.** Repositories load and save one aggregate by id. Queries belong to projections you
  build from the event stream.
- **a marketplace payout engine.** Connected accounts, transfers, platform fees and seller payouts are
  not modelled.
- **a lending system.** Financing records the money a third-party lender pays and takes back, from the
  merchant or agent side. The credit agreement, its APR, interest and instalments are yours and the
  lender's.
- **a metered-usage rater.** Order quantities are whole numbers. Rate usage first, then bill the
  result as an order.
- **a regulated-money compliance system.** Read [Money held for others](#money-held-for-others) before
  you rely on the ledger as an agent holding someone else's money.

New to event sourcing or billing terms such as *allocation*, *saga* or *projection*? The
[glossary](docs/glossary.md) explains each in a line or two.

## Install

```bash
composer require joelbutcher/billing:^0.2
```

`^0.2` takes bug-fix releases of the second beta and never a new beta, since each beta may break the
PHP API. Move to the next one by changing the constraint, after reading its upgrade note. See
[Stability](docs/stability.md#versioning).

| Requirement | Version |
|---|---|
| PHP | `~8.4.0 \|\| ~8.5.0` |
| `joelbutcher/ledger` | `^0.1.1` |
| `brick/money` | `^0.10.3 \|\| ^0.11.2 \|\| ^0.15.1` |
| `brick/math` | `^0.14.4 \|\| ^1.0` |
| `brick/date-time` | `^0.8` |
| `eventsauce/eventsauce` | `^3.9` |
| `gosuperscript/monads` (`Result` and `Option`) | `^1.3` |
| `php-standard-library/php-standard-library` | `^6.0` |
| `psr/clock` | `^1.0` |
| `psr/event-dispatcher` | `^1.0` |

## A first look

Draft an order, add a line, apply a discount and place it. Placing it fixes the price. After that,
the order refuses to change.

```php
use Brick\DateTime\Instant;
use Brick\Money\Currency;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ordering\DiscountKind;
use JoelButcher\Billing\Contracts\Ordering\DiscountSnapshot;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\OrderOrigin;
use JoelButcher\Billing\Contracts\Ordering\TaxLine;
use JoelButcher\Billing\Contracts\Ordering\TaxTreatment;
use JoelButcher\Billing\Contracts\Shared\CustomerId;
use JoelButcher\Billing\Core\Ordering\Command\DraftOrder;
use JoelButcher\Billing\Infra\Ordering\Order;

use function Superscript\Monads\Option\None;

$order = Order::draft(new DraftOrder(
    OrderId::fromString('order-1001'),
    CustomerId::fromString('cus-42'),
    OrderOrigin::Checkout,
    Currency::of('GBP'),
));

$order->addLine(new OrderLine(
    lineId: LineId::fromString('line-1'),
    externalProductRef: None(),
    description: 'Walking boots',
    quantity: 2,
    unitAmount: Money::of('40.00', 'GBP'),
    lineDiscounts: [],
    taxLines: [new TaxLine('vat_standard', 'VAT 20%', TaxTreatment::Exclusive, Money::of('16.00', 'GBP'))],
    lineTotal: Money::of('96.00', 'GBP'), // 2 x 40.00 + 16.00 exclusive tax
));

$order->applyDiscount(new DiscountSnapshot(None(), 'Spring sale', DiscountKind::Fixed, Money::of('6.00', 'GBP')));

$order->place(Instant::of(1_767_225_600));

$order->state();                         // OrderState::Placed
$order->amountDue()->expect('placed');   // GBP 90.00, fixed at placement

$order->addLine($anotherLine);           // throws DomainException: lines are frozen once placed
```

Every aggregate works this way. It refuses an illegal change instead of quietly accepting it, and the
decision itself lives in a pure policy you can test on its own.

[`examples/01-place-an-order.php`](examples/01-place-an-order.php) is a runnable version of this
snippet. [Getting started](docs/getting-started.md) takes an order all the way to paid and into the
ledger in about ten minutes, with no framework and no database.

## The nine contexts

| Context | Aggregate | What it owns |
|---|---|---|
| **Ordering** | `Order` | The customer's commitment. The price is fixed at placement. An order counts as paid because funds were allocated to it, not because a payment succeeded. |
| **Payments** | `Payment` | One attempt to collect money through one provider: instant charge, authorize-then-capture, direct debit mandate or recurring card. A decline is an outcome, not an error. |
| **Refunds** | `Refund` | A requested reversal, its submission to the gateway and the ledger transaction it produces once paid out. |
| **Allocation** | `Allocation` | Which funding source paid which obligation, down to the line where that matters. Records any overpayment and reverses by compensation. |
| **CustomerBalance** | `CustomerBalance` | Stored customer credit, spent on orders or paid back through the gateway, plus a mirror of any balance the provider holds and a check that catches drift between them. |
| **Ledger** | `Ledger` | The double-entry journal, built on [`joelbutcher/ledger`](https://github.com/joelbutcher/ledger-php). Every entry must balance in each currency or it is refused. |
| **Financing** | `LenderAdvance`, `LenderStatement` | Money a third-party lender pays for one or more orders: the advance, commission, and money going back as a clawback or a refund to the lender. A lender's statement is checked line by line against those facts, and its net booked. |
| **Settlement** | `Settlement` | A provider's payout report matched against known transactions, with each mismatch recorded as a typed discrepancy. |
| **Process** | *(nine process managers)* | Sagas that coordinate the contexts above. They decide what should happen next and leave carrying it out to you. |

[Concepts](docs/concepts.md) explains how the contexts fit together.

## What you provide

The core declares interfaces, and your application implements them. Several have a working
implementation shipped for tests or for the common case.

| You provide | Interface | Shipped help |
|---|---|---|
| The current time | `Psr\Clock\ClockInterface` (PSR-20) | `Testing\InMemory\FrozenClock` (tests) |
| Fresh ULIDs | `Contracts\Ports\IdGenerator` | `Testing\InMemory\SequentialIdGenerator` (tests) |
| An atomic "act once" claim | `Contracts\Ports\IdempotencyGuard` | `Testing\InMemory\InMemoryIdempotencyGuard` (tests) |
| Durable timers | `Contracts\Ports\DeadlineScheduler` | `Testing\InMemory\InMemoryDeadlineScheduler` (tests) |
| Saga state with compare-and-set, saved together with the saga's effects | `Contracts\Process\ProcessStateStore` | `Testing\InMemory\InMemoryProcessStateStore` (tests) |
| Outstanding obligations per order, read from your projection | `Contracts\Process\ObligationTargetResolver` | None |
| Available customer balance per order, read from your projection | none: you build `Contracts\Process\AvailableBalance` values | None |
| One adapter per gateway capability, a registry and a webhook translator per provider | `Contracts\Ports\Gateway\*` | Recording fakes and `SimpleGatewayRegistry` |
| One aggregate repository per context, over your EventSauce `MessageRepository` | `{Context}Repository` | EventSauce's `EventSourcedAggregateRootRepository` |
| Your account codes | `Contracts\Ledger\ChartOfAccounts` | `DefaultChartOfAccounts`, `AgencyChartOfAccounts`, `SegregatedAgencyChartOfAccounts` |
| Which bank account each sum is held in | `Contracts\Ledger\HoldingBasisRouting` | `SingleBasis`, `BasisPerProvider` |
| Which bank account a payout lands in (optional) | `Contracts\Ledger\PayoutBankRouting` | `SingleBank` (the default), `BankPerCurrency` |

Beyond these interfaces, your integration also runs the sagas (the process managers that coordinate
the contexts). Before a saga handles an event, you look up the figures it asks for, such as what an
order still owes. Afterwards you save its new state together with the actions it decided on, carry
those actions out in order, and hand any timer it set back to it when the timer goes off.
[Integration](docs/integration.md) covers each step.

## Money held for others

The core records and enforces what you configure. No regime's segregation, calculation,
reconciliation or timing rules are built in, and whether an arrangement satisfies your regulator is
your call.

Under some agency agreements, payment to the agent (a booking agent or a reseller, say) discharges the
customer, so the money is the principal's once collected and is owed onward to it. Whether yours do,
and so which basis you hold each sum on, is a question for your own terms.

What the core gives you:

- **Two agency charts.** `AgencyChartOfAccounts` records what is owed onward to a principal, with one
  kind of bank account for money held for others. `SegregatedAgencyChartOfAccounts` keeps money held
  for customers, money held as a principal's agent and the firm's own money in separate accounts,
  routed by a `HoldingBasisRouting` you configure.
- **Placement and its reversals.** `AgencyPostingPolicy` books a placement's principal share,
  commission, fees and tax, and posts each credit note or refund against what earlier reversals
  already gave back. Post its entries *instead of* your default placement and posting entries, or the
  principal's share lands in your income.
- **Tax a principal settles itself**, elected on `PrincipalTerms` and routed to
  `principal_tax_creditor:{principal}`.
- **Remittances and transfers.** `PrincipalRemittance` and `PrincipalTaxRemittance` pay the principal;
  `TransferToOperating` and `TransferFromOperating` move money between the firm's account and money
  held for others; `FeeFundingPolicy` says which transfer a gateway fee leaves due.

What it does not do:

- There is no calculation of how much must be held and no reconciliation of held money. Nothing
  refuses a withdrawal of customer money before the commission is due, or one larger than the money
  held for that customer.
- No type moves money between the customer-money and principal-money accounts. Route each sum to one
  basis for its whole life.
- Nothing settles `tax_liability:{code}`: paying tax to the authority is yours to record.
- Remitting in batches, matching a remittance to the period it settles and reconciling it are yours.

The [ledger guide's agency section](docs/guides/ledger.md#agency) covers each of these in full, with
worked entries.

## Laravel

[`joelbutcher/billing-laravel`](https://github.com/joelbutcher/billing-laravel) is the Laravel adapter, now in beta: a
separate package that implements the ports this one leaves to you. This package will never contain
framework code. [docs/laravel.md](docs/laravel.md) covers what the adapter provides, and how to wire the
core into a Laravel application yourself if you would rather not use it.

## Documentation

| | |
|---|---|
| [Documentation index](docs/README.md) | Every page, and a suggested reading order |
| [Getting started](docs/getting-started.md) | One order from draft to paid to journal entry |
| [Concepts](docs/concepts.md) | The rules that save you expensive mistakes |
| [Glossary](docs/glossary.md) | The terms these docs use, each in a line or two |
| Guides | [Ordering](docs/guides/ordering.md) · [Payments](docs/guides/payments.md) · [Refunds](docs/guides/refunds.md) · [Allocation](docs/guides/allocation.md) · [Customer balance](docs/guides/customer-balance.md) · [Ledger](docs/guides/ledger.md) · [Financing](docs/guides/financing.md) · [Settlement](docs/guides/settlement.md) · [Process managers](docs/guides/process-managers.md) |
| [Integration](docs/integration.md) | Every port, the saga runner, facts, effects and webhooks |
| [Extending](docs/extending.md) | Your own sagas, gateways, charts and posting policies |
| [Testing](docs/testing.md) | The shipped fakes and the aggregate scenario DSL |
| [Laravel](docs/laravel.md) | The Laravel adapter, and wiring the core into Laravel yourself |
| Reference | [Event names](docs/reference/event-names.md) · [Class names](docs/reference/class-names.md) · [Transaction types](docs/reference/transaction-types.md) · [Sagas](docs/reference/sagas.md) · [Stability](docs/stability.md) |
| [Examples](examples/README.md) | Runnable scripts, each run by the test suite |
| [Changelog](CHANGELOG.md) | What changed in each release |

## Contributing

Issues and pull requests are welcome. [CONTRIBUTING.md](CONTRIBUTING.md) has the short version, and
[docs/contributing.md](docs/contributing.md) covers setup, the quality gates every change must pass and
the rules for changing the core. Report security issues privately, as [SECURITY.md](SECURITY.md)
describes.

## License

MIT. See [LICENSE](LICENSE).
