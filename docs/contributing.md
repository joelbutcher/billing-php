# Contributing

How to work on the package itself: setup, the commands, the gates every change has to pass, and the
rules that keep the core sound. If you are integrating the package rather than changing it, start at
[getting started](getting-started.md).

Open an issue before a pull request, and search past issues and pull requests first:
[CONTRIBUTING.md](../CONTRIBUTING.md#issue-first) has the policy.

- [Setup](#setup)
- [Commands](#commands)
- [Running a subset](#running-a-subset)
- [Quality gates](#quality-gates)
- [Fictional names only](#fictional-names-only)
- [The layering perimeter](#the-layering-perimeter)
- [Framework-free CI](#framework-free-ci)
- [How the suites are organised](#how-the-suites-are-organised)
- [Rules for changing the core](#rules-for-changing-the-core)

---

## Setup

```bash
git clone <your fork>
cd billing-core-php
composer install
composer before-stopping   # should be green before you change anything
```

You need PHP 8.4 or 8.5 with a coverage driver (Xdebug or PCOV) for the coverage and mutation gates.

If you use Claude Code, the shared `.claude/settings.json` formats each PHP file it edits, runs the fast
gates (format, lint, types and the framework-free PHPUnit run) before it finishes and sends any failure
back to it, and asks you before it edits gate configuration or a stored payload fixture. It does not run
mutation testing, so still run `composer before-stopping` before you open a pull request. Put personal
overrides in `.claude/settings.local.json`, which git ignores.

## Commands

```bash
composer format          # mago fmt
composer format:check    # mago fmt --check
composer lint            # mago lint
composer lint:fix        # mago lint --fix --unsafe --format-after-fix

composer test            # test:unit + test:types
composer test:unit       # phpunit, gated at 100% line coverage
composer test:types      # phpstan, level max
composer test:features   # behat --strict
composer test:mutation   # infection, zero escaped and zero uncovered mutants
composer test:guard      # the layering perimeter

composer before-stopping # the full gate, in order
```

`composer before-stopping` runs the format check, lint, types, unit, features,
perimeter and mutation, in that order. Run it before you open a pull request. CI runs the same gates
on every pull request, and the CI result, not a summary pasted into the description, is what decides
whether it can be merged.

## Running a subset

`composer test:unit` enforces 100% coverage across the whole run, so a filtered run of it always fails.
For quick iteration use the framework-free config, which runs the same tests with no coverage
extension:

```bash
XDEBUG_MODE=off vendor/bin/phpunit -c phpunit.core.xml.dist --filter OrderPolicyTest
XDEBUG_MODE=off vendor/bin/phpunit -c phpunit.core.xml.dist tests/Unit/Ordering

vendor/bin/behat --strict features/ordering.feature
vendor/bin/behat --strict features/ordering.feature:12    # one scenario, by line

# Mutation-test one file rather than the whole repository
PAO_DISABLE=1 XDEBUG_MODE=coverage vendor/bin/infection --threads=4 --filter=src/Core/Ordering/OrderPolicy.php
```

Always finish with the unfiltered `composer test:unit`, because coverage is measured across the whole
run.

**Set `PAO_DISABLE=1` whenever you call Infection directly.** `composer test:mutation` sets it for you.
`laravel/pao` rewrites PHPUnit's output when it detects that an AI agent is running it. Infection reads
that output to decide whether a mutant was killed, and with the rewritten output it counts every
mutant as killed.

`composer test:mutation` also runs `tools/check-mutation-escapes.php` after Infection. Infection's
`--min-msi=100` compares a rounded score, so 4085 killed out of 4087 prints "99%" and still exits 0.
The wrapper reads the exact counts from `build/infection-summary.json` and fails on any escaped or
uncovered mutant, or when the log is missing. A real pass ends with:

```
mutation-gate: 4085 mutants, 0 escaped, 0 uncovered.
```

A filtered `vendor/bin/infection` run does not call the wrapper, so read its escaped count yourself. The wrapper's own pass and failure cases are pinned by `tests/Tooling/CheckMutationEscapesTest.php`.

## Quality gates

| Gate | Threshold | Scope |
|---|---|---|
| PHPStan | level `max` | `src`, `tests`, `examples` |
| Line coverage | 100%, enforced by the `Superscript\PhpunitCoverage` extension | `src/Contracts`, `src/Core` |
| Mutation | zero escaped and zero uncovered mutants (100% MSI **and** 100% covered MSI, counted exactly) | `src/Contracts`, `src/Core` |
| Behat | `--strict`: no undefined or pending steps | every file in `features/` |
| Perimeter | zero violations and zero skipped checks | all namespaces in `mago.toml` |

None of these is advisory. Two things follow from the mutation gate that are worth knowing before you
write code:

- **Coverage is not enough.** Every branch needs an assertion that fails when the branch flips. A
  guard clause with no test asserting the *refusal* will show up as an escaped mutant.
- **Code with no observable consequence cannot survive.** If no test can tell a mutant from the
  original, the usual fix is to delete the condition, not to add a test.

PHPUnit runs with `executionOrder="random"`, `failOnWarning`, `failOnRisky`, `failOnEmptyTestSuite` and
`beStrictAboutOutputDuringTests`. Order-dependent tests and stray `dump()` calls fail the build.

## Fictional names only

Examples, fixtures, tests and docs use made-up names: `acme_lender`, a `LEVY` tax code, a customer
called `cus_1`. Never name real companies, products or people, even in a comment. Public payment
providers used as example `Provider` values (`stripe`, `gocardless`, `adyen`) and public taxes (`VAT`)
are fine.

## The layering perimeter

The package has four shipped namespaces, in a strict dependency order:

| Namespace | Contains | May import |
|---|---|---|
| `Contracts` | ports, value types, ids, aggregate-root and repository interfaces | the allowlist only |
| `Core` | command DTOs, events, pure policies, process managers, event-name maps | the allowlist, plus `Contracts` |
| `Infra` | EventSauce aggregate roots, tenant and causation decorators | the allowlist, plus the two above |
| `Testing` | in-memory ports, recording gateway fakes, the scenario DSL | the allowlist, the three above, plus PHPUnit's `Assert`, `AssertionFailedError`, `TestCase` and attributes |

The allowlist is short: PHP itself, `Brick\DateTime`, `Brick\Math`, `Brick\Money`,
`EventSauce\EventSourcing`, `Psl`, `Psr` and `Superscript\Monads`. There is no HTTP client, ORM,
container or logger, so a framework dependency cannot creep in one import at a time.

`composer test:guard` enforces this with `mago guard --perimeter`, configured in `mago.toml`. The
`layering` list there is ordered. A namespace may depend on those declared before it and never on those
after, which is how "`Contracts` must not depend on `Core`" is checked. It is also why aggregate-root
interfaces take domain value types (`addLine(OrderLine)`) and not Core's command DTOs
(`AddOrderLine`). Test code under `JoelButcher\Billing\Tests` is unrestricted, and `features/` is
excluded because Behat contexts live in the global namespace.

The guard goes through `tools/run-mago-perimeter.php` rather than calling mago directly. When
configuration is missing, mago exits 0 and prints "No issues found" while having *skipped* the checks.
The wrapper refuses to pass in that case. It also refuses when a namespace in `layering` has no rule.
A real run ends with:

```
guard-wrapper: perimeter evaluated across 5 namespaces, all ruled.
```

Treat a run without that line as a failure.

## Framework-free CI

The perimeter catches imports. It cannot catch a framework package sneaking into `require`, so CI also
checks from the other direction. The **Core CI** workflow removes every Laravel dev dependency
(`illuminate/*`, `orchestra/testbench`, `larastan/larastan` and the other Laravel tooling), fails if
any framework package remains, then runs PHPStan with `phpstan.core.neon` and PHPUnit with
`phpunit.core.xml.dist` on PHP 8.4 and 8.5. A second job holds the 100% mutation score.

Never add a framework dependency to `require`. Framework packages are only allowed under
`require-dev`, for tooling.

The **Code Quality** workflow runs format, lint, PHPStan, the perimeter, the unit suite with coverage
(on both PHP versions) and Behat, each as its own job.

## How the suites are organised

| Suite | Location | What it tests |
|---|---|---|
| Unit | `tests/Unit` | Pure Core and Contracts logic: policies, lifecycles, value objects and every saga |
| Contract | `tests/Contract` | The Infra layer against EventSauce: aggregate behaviour, event serialization round-trips, the message decorators |
| Examples | `tests/Examples` | Runs every script in `examples/` and asserts its outcome, and pins the reference catalogues in `docs/reference/` to the code |
| Features | `features/` | Behat specifications in domain language, one file per context plus `foundation.feature`, an EventSauce smoke test |

Each context has an event serialization test that sends every event through the inflector and
`PayloadValues` and back. Most are `{Context}EventSerializationTest` in `tests/Contract`. Ordering's is
`tests/Unit/Ordering/OrderEventsSerializationTest`. `tests/Contract/Ledger/TransactionTypeWireNamesTest`
and `TransactionTypeRegistrationTest` pin every transaction type's wire name and its registration for
replay.

Those tests encode and decode with the same code, so a key renamed on both sides still passes them.
`tests/Contract/StoredPayloads` reads back messages exactly as an event store holds them: one JSON
fixture per stored event name (`billing.order.placed.json`), plus older shapes of some events
(`billing.payment.initiated@without-optional-keys.json`) that must still decode. A fixture is written
once and never changed. CI fails a pull request that edits, renames or deletes one.

The feature files are the readable specification. Read the relevant one before changing a context's
behaviour.

## Rules for changing the core

**Put decisions in policies.** An aggregate root guards by calling a pure static policy in `Core`, then
records events. New decision logic belongs in the policy, where it can be tested to a 100% mutation
score with no test doubles.

**Guard first, record last.** Never `throw` after `recordThat()`. `recordThat()` applies the event
before buffering it, so by the time the exception is raised the state has moved and the version has
advanced. A caller that catches the refusal and persists anyway would write that event into permanent
history, and no later deploy can remove it. If a fact belongs in history whatever the outcome, it is
not a refusal. Either split it into two commands, or record both facts and return a `Result`.

**Assert refusals with `AggregateScenario::thenFailsWith()`, with the message.** It also asserts that
nothing was recorded, which `expectException` cannot see. Pass the second argument, a substring of the
message, whenever a context has more than one guard throwing the same class. Most do, and without it a
test can pass on the wrong refusal. See [testing](testing.md#the-scenario-dsl).

**Keep static factories thin.** `whenCreating()` cannot assert that a refusing factory recorded
nothing, because the factory throws instead of returning. Guard before `new self(...)` is checked in
review, not by a test.

**Never rename a permanent identifier.** Serialized event names, stored class names
(`billing.order_id`, `billing.order`), transaction-type wire names, `ProcessType` values,
`PayloadValues` shapes, stored enum values and saga state shapes are frozen (see
[stability](stability.md)). Add a new event rather than renaming one. Register each event in its
context's `{Context}EventNames::MAP`. `EventNames::merge()` fails fast on a malformed name, a
duplicated class or a duplicated name. A new aggregate root also needs its id type in
`IdentifierNames::MAP` and itself in `AggregateRootNames::MAP`, pinned in `StoredClassNamesTest`;
`StoredClassNameRegistrationTest` fails until both are done.

**Add a stored payload fixture for every new event.** Serialize one message of it with
`BillingClassNames::inflector()` and `ConstructingMessageSerializer`, and save the JSON as
`tests/Contract/StoredPayloads/Fixtures/{event name}.json`. `StoredPayloadsTest` fails until every
stored event name has one. When you add a payload key with a default, add a fixture of the older shape
without it, named `{event name}@{what is different}.json`. Never edit an existing fixture: if the code
no longer reads one, the change breaks stored data.

**CI compares every pull request with its base branch.** The **Stored data** workflow fails a pull
request that removes a stored name (an event name, id type or aggregate type name, transaction-type
wire name, retired wire name or `ProcessType` value) or that changes an existing stored payload
fixture. It runs the base branch's copy of `tools/check-stored-names.php` and
`tools/check-stored-payload-fixtures.php`, so you can run the same checks locally against `main`:

```bash
php tools/check-stored-names.php origin/main
php tools/check-stored-payload-fixtures.php origin/main
```

**Register new transaction types.** A new `TransactionType` must be added to
`TransactionTypeNames::default()` and pinned in `TransactionTypeWireNamesTest`. Encode every Brick
value in a payload through `PayloadValues`.

**Meet the gates; never change them to pass.** The **Gate integrity** workflow fails a pull request
that adds a suppression (`@phpstan-ignore`, `@codeCoverageIgnore`, `@infection-ignore`, `@mago-expect`
or `@mago-ignore`) or touches gate configuration: `phpstan*.neon*`, `phpunit*.xml*`, `infection.json5`,
`mago.toml`, `behat.yml.dist`, `tools/`, `tests/Tooling/`, `.github/` or the `scripts` of
`composer.json`. Tests may use `@phpstan-ignore argument.type` to pass an invalid argument to a guard on
purpose; nothing else is allowed. It also warns when a change deletes tests or scenarios. If a gate
itself must change, say why in the pull request, and a maintainer approves it with the
`gate-change-approved` label. Run the same check locally with
`php tools/check-gate-integrity.php origin/main`.

**Keep tenancy in headers.** `TenantId` never appears in aggregate state or an event payload.

**Keep repositories narrow.** Repository contracts load and persist one stream. Do not add query
methods. Reads belong to projections.

**Update the docs with the code.** If a change adds an event, a transaction type or a saga, update the
matching page in `docs/reference/`. The Examples suite fails until you do. Describe the change in your
pull request, with an upgrade note for anything that breaks the PHP API. Those descriptions become the
GitHub release notes, which a workflow copies into [CHANGELOG.md](../CHANGELOG.md) when the release is
published, so do not edit the changelog by hand.

Conventions: `declare(strict_types=1);` in every file, one import per line, value objects
`final readonly` and validated in the constructor, and `Psl` preferred over raw array and string
functions. Docblocks explain *why*. Keep that up in new code.
