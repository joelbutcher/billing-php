# Examples

Small, runnable PHP scripts that use the package the way an application would. They need no
framework and no database: everything runs in memory, using the test doubles that ship in the
`JoelButcher\Billing\Testing` namespace.

## Running them

From a clone of the repository:

```bash
composer install
php examples/01-place-an-order.php
```

Each script prints a short JSON summary of what happened. Read the script alongside its output:
the comments explain each step and why it is there.

Every example is also run by the test suite (`tests/Examples/ExampleScriptsTest.php`), which
checks its summary. If an example stops working, or starts showing something different, the build
fails. That is what keeps these scripts, and the documentation that quotes them, accurate.

## The examples

| Script | What it shows | Read with |
|---|---|---|
| [`01-place-an-order.php`](01-place-an-order.php) | Draft an order, add a taxed line and a discount, and place it. The amount due is frozen at placement, the order replays to the same figure from its events, and a placed order refuses amendment with a `DomainException`. | [Ordering guide](../docs/guides/ordering.md) |
| [`02-pay-an-order.php`](02-pay-an-order.php) | The [getting started](../docs/getting-started.md) walk-through: place an order, open its allocation, charge a card through `FakeInstantChargeGateway`, record the capture as a webhook would, allocate the money, mark the order paid from the allocation total, and post the placement and charge journal entries. | [Getting started](../docs/getting-started.md) |
| [`03-expected-failures.php`](03-expected-failures.php) | Values versus exceptions: a card decline comes back as `Err(GatewayError)`, spending more stored credit than a customer holds as `Err(BalanceRejection)`, and an unbalanced journal entry throws `UnbalancedJournalEntry`. | [Concepts](../docs/concepts.md) |
| [`04-a-saga-decides.php`](04-a-saga-decides.php) | `OrderSettlementProcess` called directly as a pure function: messages built with the headers sagas need, the ordered effects in its reaction, an empty reaction on redelivery, and identical effect keys from a fresh instance. | [Process managers guide](../docs/guides/process-managers.md) |
| [`05-process-runner.php`](05-process-runner.php) | A minimal integration loop: sagas built through a factory with their time windows, a state store with compare-and-set and keyed effects, facts resolved from a read model, and effects applied in order. A captured payment allocates itself, and your own handler marks the order paid. | [Integration](../docs/integration.md) |
| [`06-webhook-translation.php`](06-webhook-translation.php) | A `GatewayEventTranslator` for a fictional provider, "acme": raw webhooks in, core commands out, idempotent through `IdempotencyGuard`. A redelivered webhook changes nothing, and the payment ignores a duplicate gateway event id on its own. | [Payments guide](../docs/guides/payments.md) |
| [`07-refund.php`](07-refund.php) | Refund part of a paid order: the request as a `Result`, submission through `FakeRefundGateway`, success producing the ledger entry that reverses income, the allocation reversed and the order marked partially refunded. A request for more than is left is rejected as a value. | [Refunds guide](../docs/guides/refunds.md) |
| [`08-failure-handling.php`](08-failure-handling.php) | An effect that keeps failing: the deadline scheduler is down while one order is placed, so arming its deadline is retried, then parked with its attempts and last error. The parked effect holds back only its own process, so a second order in the same tenant is paid meanwhile. Retrying the parked process applies the stuck effect and everything held behind it, in order. | [Integration](../docs/integration.md#when-something-keeps-failing) |

## The support directory

[`support/`](support) holds the code the examples share. Some of it stands in for ports the package
deliberately does not ship, because how you store and run things is your application's decision.
They are references to read, not production code.

| File | What it is |
|---|---|
| [`bootstrap.php`](support/bootstrap.php) | What every example requires first. Loads Composer's autoloader and `InMemoryBilling` with its collaborators, and defines two output helpers. Scripts that use the saga runner, the translator or `PaidOrder` require those files too. |
| [`InMemoryBilling.php`](support/InMemoryBilling.php) | The wiring every example uses: the package's one class-name inflector (`BillingClassNames::inflector()`), the message decorator chain (time of recording from the shared `FrozenClock`, event id, tenant, causation, correlation) and a repository per aggregate over one in-memory message store. |
| [`CorrelationDecorator.php`](support/CorrelationDecorator.php) | The decorator the package leaves to you: the workflow each message belongs to, which only your application knows. |
| [`QueuedDispatcher.php`](support/QueuedDispatcher.php), [`MessageLog.php`](support/MessageLog.php), [`OnEvent.php`](support/OnEvent.php) | A run-to-completion message queue, a log of every recorded message, and a one-event handler. |
| [`SagaFactory.php`](support/SagaFactory.php), [`SagaDefinition.php`](support/SagaDefinition.php) | Builds the shipped sagas with the time windows you choose, fresh or from saved state. Example 5 hands its `restore()` to the package's `InMemoryProcessStateStore`, which saves each saga's `state()` and rebuilds the saga on load. |
| [`ProcessRunner.php`](support/ProcessRunner.php) | The process runner: correlate, route, load, resolve facts, handle, save, apply. |
| [`ReadModel.php`](support/ReadModel.php), [`EffectApplier.php`](support/EffectApplier.php), [`CommandHandler.php`](support/CommandHandler.php) | The runner's collaborators: a projection that answers the sagas' fact requests, an effect applier that keeps effect order per process, honours causation, and parks an effect that keeps failing, and a handler for the commands `OrderSettlementProcess` issues. |
| [`AcmeEventTranslator.php`](support/AcmeEventTranslator.php) | The webhook translator used by example 6. |
| [`PaidOrder.php`](support/PaidOrder.php) | Example 2's flow condensed into one call, so example 7 can start from a paid order. |

These files are loaded with `require_once`; Composer does not autoload anything under `examples/`.
