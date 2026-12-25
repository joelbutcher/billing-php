# AGENTS.md

This file guides AI coding agents, and the people using them, when working with code in this repository. It is
written for any agent; `CLAUDE.md` only imports it.

## What this is

`joelbutcher/billing` is a framework-agnostic, event-sourced billing core for PHP 8.4/8.5 (a library,
not an app). It is built on EventSauce, takes its double-entry journal from `joelbutcher/ledger`, and has
nine bounded contexts: Ordering, Payments, Refunds, Allocation,
CustomerBalance, Ledger, Financing, Settlement and Process (the sagas). It ships no HTTP, database, queue or
framework code. Consumers implement the ports. `docs/contributing.md` is the full contributor reference, and
`docs/concepts.md` explains the domain model.

## Commands

```bash
composer format / format:check   # mago fmt
composer lint / lint:fix         # mago lint
composer test:types              # phpstan level max (src, tests, examples)
composer test:unit               # phpunit with a 100% line-coverage gate (src/Contracts, src/Core)
composer test:features           # behat --strict
composer test:guard              # layering perimeter (mago guard via tools/run-mago-perimeter.php)
composer test:mutation           # infection: zero escaped AND zero uncovered mutants
composer before-stopping         # the full gate, in CI order. Must pass before a PR.
```

Running a subset: `composer test:unit` always fails when filtered, because coverage is measured across the
whole run. Iterate with the coverage-free config instead, then finish with the unfiltered run:

```bash
XDEBUG_MODE=off vendor/bin/phpunit -c phpunit.core.xml.dist --filter OrderPolicyTest
XDEBUG_MODE=off vendor/bin/phpunit -c phpunit.core.xml.dist tests/Unit/Ordering
vendor/bin/behat --strict features/ordering.feature:12          # one scenario, by line
PAO_DISABLE=1 XDEBUG_MODE=coverage vendor/bin/infection --threads=4 --filter=src/Core/Ordering/OrderPolicy.php
```

**Always set `PAO_DISABLE=1` when you call Infection directly.** `laravel/pao` rewrites PHPUnit output for AI
agents, and Infection then counts every mutant as killed, giving a false 100%. A filtered Infection run skips
`tools/check-mutation-escapes.php`, so read the escaped count yourself. A real pass of the full gate prints both
of these lines:

```
guard-wrapper: perimeter evaluated across 5 namespaces, all ruled.
mutation-gate: N mutants, 0 escaped, 0 uncovered.
```

Treat a guard run without the `guard-wrapper:` line as a failure: when mago's config is missing it skips the checks
and still says "No issues found".

PHPUnit runs in random order with `failOnRisky`/`beStrictAboutOutputDuringTests`, so a test that depends on
order, or a stray `dump()`, fails the build. `@gap`-tagged Behat scenarios describe behaviour the core does not
have yet. They are excluded by default and run with `composer test:gaps`.

## Architecture

### Four layers per context, strictly ordered (enforced by `mago.toml` `[guard.perimeter]`)

Each context is split across the same namespaces under `src/`, for example Ordering:

- `Contracts\Ordering`: ids, value types, enums, `OrderAggregateRoot` and `OrderRepository` interfaces. May import
  only the allowlist: PHP, `Brick\{DateTime,Math,Money}`, `EventSauce\EventSourcing`, `Psl`, `Psr` and
  `Superscript\Monads`.
- `Core\Ordering`: `Command/` DTOs, `Event/` classes, **pure static policies** (`OrderPolicy`,
  `OrderMutationPolicy`, …), `OrderingEventNames::MAP` and payload helpers. May also import `Contracts`.
- `Infra\Ordering\Order`: the EventSauce aggregate root. May also import `Core`.
- `Testing`: the in-memory ports, recording gateway fakes and the `AggregateScenario` DSL. This ships as production code.

Each layer may also import the same layer of `joelbutcher/ledger` and the ones below it
(`JoelButcher\Ledger\Contracts` from `Contracts`, and so on). A layer may never import one declared after it. This is why aggregate-root interfaces in `Contracts` take
domain value types (`addLine(OrderLine)`), not Core command DTOs. Framework packages belong only in `require-dev`.
Core CI strips every Laravel dev dependency and reruns PHPStan (`phpstan.core.neon`) and PHPUnit
(`phpunit.core.xml.dist`) to prove this.

### Aggregates guard, policies decide

An aggregate method calls a pure static policy in `Core`, which throws or returns a `Result`, and only then calls
`recordThat()`. **Never throw after `recordThat()`**: the event is applied immediately, so state and version have
already moved. New decision logic goes in the policy, where the mutation gate can test it without doubles.
Expected business outcomes (declines, rejections) are values (`Result`/`Option` from `Superscript\Monads`).
Exceptions are for illegal changes.

### Process managers (sagas) decide; the integrator acts

`src/Core/Process/*Process.php` implement `Contracts\Process\ProcessManager`. Each is a pure function of
(message, state, pre-resolved facts) → `ProcessReaction` of keyed effects (commands, deadlines, notifications). A
saga holds no repository and touches no aggregate. It correlates from message **headers**, never from payload
fields, and always within a `tenant_id`. It must be idempotent under redelivery, and it compensates rather than
rolls back. `examples/support/ProcessRunner.php` is the reference runner: correlate → route → load state → resolve
facts → handle → save (compare-and-set) → apply effects in order.

Ship a saga only when, without it, the core's own facts could contradict each other (an advance returned while the
order's allocation still reads as paid). A business choice is the consumer's: whether a default undoes the sale, or
whether to waive a balance. The consumer decides and issues a command. Policies are invariants and are not pluggable.
When a flow needs a business decision, it takes it as a pre-resolved fact through a small interface.

### Paid state comes from allocation

An order is paid because funds were **allocated** to it (the Allocation context), not because a payment succeeded.

### Stored identifiers are frozen

Event names, stored class names, transaction-type wire names, `ProcessType` values, `PayloadValues` shapes,
stored enum values, payload keys, account codes and id prefixes are already in consumers' event stores. Never rename
them. Add a new event or type instead, and give any new payload key a default so older payloads still decode. See
`docs/stability.md`.

Registration checklist (tests fail until each step is done):
- New event → its context's `{Context}EventNames::MAP`, plus that context's event serialization round-trip test.
- New aggregate root → its id in `IdentifierNames::MAP` (Core\Shared) and the root in `AggregateRootNames::MAP`
  (Infra\Shared), pinned in `StoredClassNamesTest`.
- New `TransactionType` → `BillingTransactionTypes::shipped()` (what `TransactionTypeNames::default()` holds)
  and `TransactionTypeWireNamesTest`.
- Encode every Brick value in a payload through `PayloadValues`.
- New event, transaction type or saga → update `docs/reference/`. The `tests/Examples` suite pins those catalogues
  to the code, runs every `examples/*.php` script and checks doc links.

`TenantId` lives only in message headers, never in aggregate state or payloads. Repositories load and save one
stream. Never add query methods to them.

## Never weaken the gate

The gates are the project's definition of done. If one fails, change the code or the test it is right about, never
the gate:

- Add no suppressions: no `@phpstan-ignore`, `@codeCoverageIgnore`, `@infection-ignore`, `@mago-expect` or
  `@mago-ignore`. The one exception is `@phpstan-ignore argument.type` in a test that passes an invalid argument to
  a guard on purpose.
- Don't edit thresholds or gate configuration: `phpstan*.neon*`, `phpunit*.xml.dist`, `infection.json5`,
  `mago.toml`, `behat.yml.dist`, the `scripts` of `composer.json`, `tools/`, `tests/Tooling/` or `.github/`.
- Don't delete, skip or loosen a test or an assertion to make a gate pass.

If the gate can't pass without one of these, stop and explain why in the pull request instead of working around
it.

## Before you finish

- [ ] Each new event is in its context's `{Context}EventNames::MAP` and its serialization test. Each new aggregate
      root has its id in `IdentifierNames::MAP` and itself in `AggregateRootNames::MAP`. Each new
      `TransactionType` is in `BillingTransactionTypes::shipped()`. `docs/reference/` matches.
- [ ] No stored name or payload key was renamed or removed, and every new payload key has a default.
- [ ] Every new guard has a refusal test using `thenFailsWith(Class, 'message substring')`.
- [ ] The full gate passes: `PAO_DISABLE=1 composer before-stopping`, ending with the `guard-wrapper:` and
      `mutation-gate:` lines above.

## Test suites

- `tests/Unit`: pure Core/Contracts logic, policies and every saga.
- `tests/Contract`: Infra against EventSauce, covering aggregate behaviour, serialization round-trips and decorators.
- `tests/Examples`: runs `examples/` and pins `docs/reference/`.
- `tests/Tooling`: the gate wrapper scripts.
- `features/`: Behat specs in domain language, with contexts in `features/bootstrap/` (global namespace). Read the
  relevant `.feature` before changing a context's behaviour.

Assert refusals with `AggregateScenario::thenFailsWith(Class, 'message substring')`. It also asserts that nothing
was recorded. Always pass the message, because most contexts throw the same class from several guards. For the
mutation gate, every guard needs a test asserting the *refusal*. A condition that no test can observe should be
deleted, not covered.

## Conventions

- `declare(strict_types=1);` everywhere, one import per line, value objects `final readonly` and validated in the
  constructor, `Psl` functions instead of raw array/string functions (mago lint enforces this). Docblocks explain *why*.
- Use fictional names only in code, tests, fixtures and docs (`acme_lender`, a `LEVY` tax code, `cus_1`). Never use real
  companies or people. Public providers as `Provider` values (`stripe`, `gocardless`, `adyen`) and `VAT` are fine.
- Don't edit `CHANGELOG.md` by hand. A workflow copies it from GitHub release notes, which come from PR descriptions.
  PRs are squash-merged, one concern each, link the issue they were agreed in, and carry an upgrade note for PHP API
  breaks (see `.github/PULL_REQUEST_TEMPLATE.md`). CI, not a pasted summary, proves the gates pass.
