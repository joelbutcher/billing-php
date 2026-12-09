# AGENTS.md

This file provides guidance to AI coding agents (Claude Code and others) when working with code in this repository.

## What this is

`joelbutcher/billing-core-php` — a framework-agnostic, event-sourced billing and payment orchestration
core for PHP 8.4/8.5. Nine bounded contexts (Ordering, Payments, Refunds, Allocation, CustomerBalance,
Ledger, Financing, Settlement, Process) built on EventSauce, `brick/money` and
`Superscript\Monads` (`Result`/`Option`).

No HTTP layer, no database, no queue, no framework. Consumers implement the ports. A Laravel adapter
is planned as a separate package, `joelbutcher/billing-core-laravel` — nothing framework-specific
belongs in this repo.

**Status: public beta, under active development.** Betas are `0.x` minor releases (`v0.1.0` is beta 1,
`v0.2.0` beta 2) leading to `v1.0.0`, and a patch release within a beta never breaks. The permanent-identifier rules below are
in force: event names, stored class names, `ProcessType` values, transaction-type wire names and
`PayloadValues` encodings are frozen, and `docs/stability.md` is the public promise. The PHP API
(`Contracts`, `Ports`, command DTOs, policies) may still break between betas, with an upgrade
note in the GitHub release body. A wrong PHP shape is still cheaper to fix now than after `v1.0.0`.

Docs: `README.md`, `docs/getting-started.md`, `docs/concepts.md`, `docs/glossary.md`, `docs/guides/` (one
per context plus process managers), `docs/integration.md`, `docs/extending.md`, `docs/testing.md`,
`docs/reference/` (event names, class names, transaction types, sagas — pinned by `tests/Examples`), `docs/stability.md`,
`docs/laravel.md` (planned adapter), `docs/contributing.md`, and runnable `examples/`
(each executed by `tests/Examples`).

## Design principles

> The billing core provides the primitives and invariants necessary to represent, reconcile and
> execute financial operations. It validates monetary arithmetic, records consumer-supplied tax, and
> enforces consumer-configured financial constraints. It does not prescribe commercial policies,
> customer entitlements, or jurisdiction-specific business rules.

Apply it before adding anything to the core. The full statement, with what `v1.0` does today, is in
`docs/concepts.md` → *Design principles*. In short:

- **Tax.** Record and reconcile the tax the consumer supplies; validate the arithmetic. Never derive
  tax from a rate or make a jurisdiction-specific tax decision.
- **Balances and money owed.** Stored value and money owed stay apart. A balance never goes below
  zero. Order receivables are the authoritative record of debt; a shortfall claim is an instruction to
  settle one, never the receivable itself. Chargeback debt is separate from claims. A configured limit
  caps the total the balance is responsible for settling; an opted-in balance with no limit recorded is
  unlimited.
- **Payouts.** Moving money is a core operation; deciding who may receive it, and where, is the
  consumer's.
- **Commercial products.** Gift cards, coupons, store credit and point-of-sale finance are consumer
  compositions of core primitives. Do not add them to `src/`.

When a request would put commercial policy into the core (eligibility, entitlements, expiry,
refund-destination rules, schedules, fees), push back: model the missing primitive or invariant
instead, and leave the policy to the consumer.

## Commands

```bash
composer format         # mago fmt
composer format:check   # mago fmt --check
composer lint           # mago lint
composer lint:fix       # mago lint --fix --unsafe --format-after-fix

composer test           # test:unit + test:types
composer test:unit      # phpunit, gated at 100% line coverage
composer test:types     # phpstan level max
composer test:features  # behat --strict
composer test:mutation  # infection, 100% MSI and 100% covered MSI
composer test:guard     # mago guard --perimeter (layering)

composer before-stopping  # the full gate, in order — run this before declaring work done
```

### Running a subset

`composer test:unit` runs the 100%-coverage extension, so a filtered run of it always fails the gate.
Use the framework-free config for iteration — same suites, no coverage extension:

```bash
XDEBUG_MODE=off vendor/bin/phpunit -c phpunit.core.xml.dist --filter OrderPolicyTest
XDEBUG_MODE=off vendor/bin/phpunit -c phpunit.core.xml.dist tests/Unit/Ordering

vendor/bin/behat --strict features/ordering.feature
vendor/bin/behat --strict features/ordering.feature:12     # single scenario by line

# Mutation-test one lane rather than the whole repo — PAO_DISABLE=1 is mandatory, see below
PAO_DISABLE=1 XDEBUG_MODE=coverage vendor/bin/infection --threads=4 --filter=src/Core/Ordering/OrderPolicy.php
```

**Never run Infection without `PAO_DISABLE=1`.** `laravel/pao` (require-dev) detects an AI agent
(`CLAUDECODE`, `AI_AGENT`) and swaps PHPUnit's text output for JSON. Infection decides killed-vs-escaped
by matching that text, so under an agent every mutant reads as killed and the run reports a false
100%. `composer test:mutation` sets it for you; a hand-rolled `vendor/bin/infection` call does not.
CI runs without an agent and is the honest number — if a local run disagrees with CI, trust CI.
`infection.json5` pins `tmpDir` inside `build/` so parallel worktrees do not delete each other's
coverage files mid-run.

Always finish with the unfiltered `composer test:unit`, since coverage is measured across the whole run.

## The layering perimeter

Enforced by `composer test:guard`, not by convention. Four namespaces in strict order:

| Namespace | Contains | May import |
|---|---|---|
| `Contracts` | ports, value types, ids, aggregate-root + repository interfaces | `@layer:core` only |
| `Core` | command DTOs, events, pure policies, process managers, event-name maps | `@layer:core` only |
| `Infra` | EventSauce aggregate roots, tenant/causation decorators | `@layer:core` only |
| `Testing` | in-memory ports, recording gateway fakes | `@layer:core` + PHPUnit `Assert`/`AssertionFailedError`/`TestCase`/attributes |

`@layer:core` is the allowlist in `mago.toml`: PHP natives, `Brick\{DateTime,Math,Money}`,
`EventSauce\EventSourcing`, `Psl`, `Psr`, `Superscript\Monads`. Nothing else — no HTTP client, no ORM,
no container, no logger.

Two further rules complete the perimeter, and they are enforced by different things:

- **`Contracts` must not depend on `Core`** — enforced by the guard, not by convention. The `layering`
  list in `mago.toml` is ordered, and that order *is* the intra-project grant: a namespace may depend
  on those declared before it, never on those after. `Contracts` is declared first, so `Contracts →
  Core` is a perimeter violation while `Core → Contracts` is permitted. This is why aggregate-root
  interfaces take domain value types (`addLine(OrderLine)`) rather than Core's command DTOs
  (`AddOrderLine`). The DTOs are the command-bus message layer; a handler translates one into the
  aggregate call.
- **The domain must build with no framework at all** — the one rule the guard cannot express, so CI
  checks it separately. Core CI removes every `illuminate/*`, `orchestra/testbench` and `larastan`
  package, asserts none remain, then runs PHPStan and the suite. Never add a framework dependency to
  `require`, and never import one outside `require-dev` usage in `tests/`.

`tools/run-mago-perimeter.php` wraps the guard and also fails when mago reports *skipped* checks — an
unverified perimeter is not a passing one.

## Quality gates

| Gate | Threshold | Scope |
|---|---|---|
| PHPStan | level `max` | `src`, `tests` |
| Line coverage | 100% (`Superscript\PhpunitCoverage` extension) | `src/Contracts`, `src/Core` |
| Mutation | 100% MSI **and** 100% covered MSI | `src/Contracts`, `src/Core` |
| Behat | `--strict` — no undefined or pending steps | every file in `features/` |
| Perimeter | zero violations, zero skips | all four namespaces |

None is advisory. Two consequences worth internalising before writing code:

- **Coverage is not enough for the mutation gate.** Every branch needs an assertion that fails when the
  branch flips. A guard clause with no test asserting the *refusal* will be reported as an escaped
  mutant.
- **Code with no observable consequence cannot survive Infection.** When a mutant is unkillable, the
  usual correct fix is to delete the condition, not to add a test.

PHPUnit runs with `executionOrder="random"`, `failOnWarning`, `failOnRisky`, `failOnEmptyTestSuite` and
`beStrictAboutOutputDuringTests`. Order-dependent tests and stray `dump()` calls fail the build.

## False greens

`composer before-stopping` is green end to end, and every gate in it is enforced. Two gates can report
a pass that checked nothing, so know what a real pass looks like.

**Mutation under an agent.** Infection run without `PAO_DISABLE=1` reads every mutant as killed and
reports a false 100% (see *Running a subset*). Its real success line is
`mutation-gate: N mutants, 0 escaped, 0 uncovered.` If a local Infection run ever disagrees with CI,
the local run is the suspect.

**The perimeter.** `mago guard --perimeter` exits 0 and prints "No issues found" when it has *skipped*
the checks for missing configuration, so a bare `mago guard` call is a green gate that checks nothing. `composer test:guard` therefore
runs `tools/run-mago-perimeter.php`, which fails unless mago reports having evaluated every
namespace. Its success line — `perimeter evaluated across N namespaces, all ruled.` — is the evidence
the run was real; treat its absence as a failure.

## Architecture: the things that need several files to see

### Paid-state derives from allocation, not from payment

An order becomes paid because funding was *allocated* to it, not because a gateway said yes. Allocation
is the accounting fact linking a funding source (captured payment, balance application, lender advance)
to an obligation. A chargeback reverses the allocation and the order falls back to partially paid. An
order funded by a deposit plus customer credit plus a lender advance has three sources against one
obligation, and only the Allocation context knows what is actually covered.

### Aggregates guard; policies decide

Concrete roots in `Infra/{Context}` enforce invariants by delegating to pure static Core policies,
then record events. Command methods guard, `apply*` methods mutate during replay:

```php
public function place(Instant $placedAt): void
{
    $amountDue = OrderPolicy::priceForPlacement($this->state, $this->lines, $this->discounts);
    $this->recordThat(new OrderPlaced($amountDue, $placedAt));
}
```

Put new decision logic in a policy, not in the root. That is what makes it testable to a 100% mutation
score with no doubles.

### Process managers decide; they never act

`Core\Process` holds nine sagas. `handle()` is a pure function of message, state and facts:

- Facts arrive pre-resolved in `ProcessInput`. A handler **queries nothing, generates no id, reads no
  clock**. Identities come from `$input->derivedIdentity($purpose)`; time from `$input->recordedAt()`
  (a persisted header, not a clock read) or a payload timestamp.
- Output is a `ProcessReaction` of keyed effects. No repository, no dispatcher, no aggregate access.
- Effects live in **one ordered list** because relative order is load-bearing (cancel-then-reschedule
  ≠ reschedule-then-cancel). `EffectKey` is minted from process identity + event id + ordinal, so
  re-handling one event yields byte-identical keys.
- Correlation is read from message *headers*, never a payload field, always with `tenant_id`.
- A saga must tolerate redelivery (a message changing nothing leaves an empty reaction) and must not
  complete until everything it set in motion has been acknowledged.

`Core\Process\MessageCorrelation::keyFor()` builds a `ProcessStateKey` from a message and throws naming
the missing header — use it rather than constructing keys by hand.

### Permanent identifiers

Five strings are storage/wire identifiers. Renaming a PHP class must never change them; changing one
orphans or corrupts existing data:

- **Serialized event names** — `billing.order.placed`. Declared per context in `{Ctx}EventNames::MAP`, merged by
  `Core\Shared\EventNames::merge()`, which fails fast on a malformed name, a duplicate class or a
  duplicated name. Add a new event rather than renaming one.
- **Stored class names** — `billing.order_id`, `billing.order`: what EventSauce writes as the aggregate-root
  id type and the aggregate type. Declared in `Core\Shared\IdentifierNames::MAP` and
  `Infra\Shared\AggregateRootNames::MAP` (it names Infra classes, so it cannot live in Core), and
  merged with every event map by `Infra\Shared\BillingClassNames::inflector()` through
  `Core\Shared\ClassNameMaps::merge()`, which fails fast on a duplicate class or name. Pinned in
  `tests/Contract/EventSauce/StoredClassNamesTest`. A new aggregate root needs an entry in both maps;
  `StoredClassNameRegistrationTest` scans `src` and fails until both are done.
- **`ProcessType`** — validated `lower_snake_case`, the discriminator a `ProcessStateStore` partitions on.
- **Transaction type wire names** — `charge`, `fee`, `refund_to_balance`, … Each `TransactionType` under
  `Contracts\Ledger\TransactionTypes` declares its own `wireName()`, and `Core\Ledger\TransactionTypeNames`
  maps names back to types on replay, failing fast like `EventNames`. A new type must be registered in
  `TransactionTypeNames::default()` and pinned in `TransactionTypeWireNamesTest`;
  `TransactionTypeRegistrationTest` fails until both are done. `LedgerPolicy::assertCanRecordTransaction()`
  refuses to record a type whose name is unregistered or belongs to another type, before anything is
  recorded; `LedgerPayload` repeats the check when a transaction is serialized, as a backstop for the other
  events that carry one. Consumers add their own types with `TransactionTypeNames::register()`, under names
  starting `x_`; a core name never starts with it. A removed core name moves to `TransactionTypeNames::RETIRED`
  and is never registered again.
- **`PayloadValues` wire shapes** — `Money` as `['amount' => '42.00', 'currency' => 'GBP']`, `Instant` as
  `['second' => …, 'nano' => …]`. Every event must encode Brick types through this class; a divergent
  per-context encoding would be baked into stored events forever.

Every context has an `{Context}EventSerializationTest` in `tests/Contract` pinning the round-trip.

Stored shapes only grow: a new serialized payload key must decode with a default when an older payload
lacks it, pinned by a test that decodes the older shape. A new saga state field normally does the same.
A beta before `v1.0.0` may instead add a **required** saga state field when no default is safe,
provided the release's upgrade note tells stores how to backfill it from the event store. Event payloads get no such exception.

### Header-only tenancy

`TenantId` must not appear in aggregate state or an event payload. It rides as the `tenant_id` header,
stamped by `Infra\Shared\TenantMessageDecorator`, which throws if a message already carries a
different tenant (two sources of truth = programmer error). Single-tenant consumers use
`TenantId::single()`.

### Capability routing, never brand branching

`PaymentGateway` carries only `provider()`. Everything else is a narrow capability interface
(`SupportsInstantCharge`, `SupportsAuthorizeCapture`, `SupportsMandates`, `SupportsRefunds`,
`SupportsCustomerBalance`). A lender has no port: its webhooks are translated into lender-advance
commands like any other provider's. Never `match` on a
provider name in domain code — if a flow needs to know what a provider can do, that is a capability.

A `GatewayAck` is **not** a transaction: it means the provider accepted the instruction and issued a
reference. Outcomes arrive later by webhook through a per-provider `GatewayEventTranslator`, which is
the only place provider payload shapes may appear.

### Values versus exceptions

**Expected outcomes are values**, visible in the type so a caller must handle them:
`Result<GatewayAck, GatewayError>`, `Result<SavedProcess, ConcurrentProcessModification>`,
`Result<…, BalanceRejection>`, `Result<JournalSource, ClosedAccountingPeriod>`, `Option<Money>`.

**Programmer error throws**: `UnbalancedJournalEntry`, a `LogicException` from `EventId::of()` /
`ProcessInput::recordedAt()` / `TenantMessageDecorator` (missing or conflicting headers = broken
wiring), `InvalidArgumentException` from value constructors, `UnsupportedTransactionType`,
`GatewayRegistry` misses.

### A refusal must not have mutated the aggregate

Guard first, record last: **never `throw` after a `recordThat()`**. Since a throw here means programmer
error, an event recorded on a throwing path writes a bug into permanent, immutable history — the one
defect class no later deploy can fix. `recordThat()` applies before it buffers, so state has moved and
the version has advanced before the exception is raised, and a caller that catches the refusal and
persists anyway (a unit of work, a handler translating it into a rejection) cannot distinguish the leaked
event from a legitimate one.

If a fact belongs in history whatever the outcome, it is not a refusal: either split it into two commands
(one records the unconditional fact, the second guards), or record both facts and answer with a `Result` —
as `ingestGatewayApplication()` does for an authoritative gateway fact.

Assert every refusal with `AggregateScenario::thenFailsWith()`, never `expectException`. The former also
asserts that nothing was recorded; the latter ends the test at the throw and cannot see the buffer. Since
`Infra` is outside the coverage and mutation gates, that assertion is the only automated check on this
ordering — a refusal test written any other way is an unguarded root. See `docs/extending.md` →
*Things you should not do*.

Pass the second argument — `thenFailsWith(DomainException::class, 'lines are frozen once placed')`, a
substring match — whenever a context has more than one guard throwing the same class. Most do, so the
type alone will not tell you *which* guard fired and a test can pass on the wrong refusal. Creating
commands go through `whenCreating()`, which reaches static factories but cannot assert the recorded-
nothing half of a refusal: the factory throws instead of returning, so its buffer is unreachable. Guard
before `new self(...)` is therefore a review rule, not a tested one. `docs/testing.md` → *The scenario
DSL* covers `thenState()`, `thenReplayFailsWith()` and `andReleased()` too.

### Aggregates reject rather than cap — unless the money has already arrived

Applying £100 of a £60 balance does not apply £60 — it refuses (`features/customer_balance.feature`,
*Applying more than the balance is refused rather than capped*). Capping would move a different amount
than the caller asked for, and a saga built on the request would under-distribute the rest. Preserve this
when adding operations.

The exception is not a context but a *direction*, and `Core\Allocation\AllocationMatching` holds both
halves of it in one class:

- `match()` **caps**. It is a pure static policy — it returns an `AllocationMatch` of `(applied, excess)`
  and records nothing itself. Allocating £50 of captured funding to a £42 obligation caps the match at
  £42, and `Allocation`, which calls `match()` and then guards the excess, records
  `AllocationOverpaymentDetected` for exactly £8 (`features/allocation.feature`, *Overpayment caps at the
  obligation and detects the exact excess*). The money is already in the merchant's hands. Refusing would
  not send it back — it would leave real cash recorded against no obligation at all — so the excess
  becomes a fact the consumer must dispose of (refund it, or credit it to the balance) rather than a
  refusal the caller has no way to act on.
- `reverse()` **rejects**. Reversing more than is currently allocated throws, in the same class, because
  a reversal is an *instruction* and not an arrival: nothing has landed that must be accounted for
  whatever the outcome.

So the rule when adding an operation: **refuse when the caller can still act on the refusal; cap and emit
the exact excess as a fact only when the money has irrevocably arrived and refusing would lose it.**
Overpayment is one of two cases in the core that meet the second test today. The other is its mirror: a
top-up's chargeback, where the scheme has already *taken* the money. `recoverChargeback()` on the
customer balance gives up what the balance holds and records the rest as owed by the customer, in one
fact, so the claim is split rather than capped and the balance never goes negative. Do not read either as licence to cap anywhere else.

### The ledger balances or refuses

`JournalEntry::of()` sums debits and credits per currency and throws `UnbalancedJournalEntry` on any
difference, or on an empty entry. `JournalLine` amounts are strictly positive — direction is the side,
not the sign. There is no tolerance and no rounding allowance.

## Conventions

- `declare(strict_types=1);` in every file. One import per line.
- Value objects are `final readonly`, validating in the constructor.
- EventSauce is the core's foundation, not a swappable layer, so aggregate roots are named for what they
  are: `Infra\{Context}\{Name}` (`Infra\Ordering\Order`), with the decorators and stored-name maps in
  `Infra\Shared`. `Refund` and `LenderAdvance` share a short name with their ledger transaction types;
  alias the transaction type (`as RefundTransaction`) where a file needs both.
- Domain ids extend `Contracts\Shared\Identifier`; aggregate-root ids extend `AggregateRootIdentifier`
  (which is also an EventSauce `AggregateRootId`). Equality is type-safe — same exact runtime class *and*
  value.
- Docblocks carry the *why*, and the existing ones are unusually load-bearing (they record the reasoning
  behind non-obvious designs, e.g. `AddressedCommand::causedBy()`, `ProcessStateStore`,
  `ProcessInput::recordedAt()`). Read them before changing behaviour.
- Docblocks and comments are guidance for a consuming developer: what the class or method is for, how to
  call it, what it returns or refuses and why. Present tense, short paragraphs, at most one bold warning.
  No spec, decision or review identifiers, no references to internal process, plans or pull requests, and
  no history narration ("used to", "previously"). Keep the reasoning; skip docblocks that only restate a
  signature.
- Repository contracts are deliberately narrow — address a stream and persist events, no `find`/`query`/
  `list`. Reads belong to projections the consumer owns. Do not add query methods.
- `Psl` (`Iter\`, `Vec\`, `Str\`, `Type\`, `Math\`) is preferred over raw PHP array/string functions.
- Time comes from a PSR-20 `Psr\Clock\ClockInterface`; the core declares no clock port of its own.
  Convert between `DateTimeImmutable` and `Instant` only through `Core\Shared\Instants`, never by hand.
  `Testing\InMemory\FrozenClock` is a PSR-20 clock; `instant()` reads back its exact `Instant`.
- Names in examples, fixtures, tests and docs are fictional (`acme_lender`, `LEVY`); see
  `docs/contributing.md` → *Fictional names only*.
- `features/*.feature` are the readable specification of each context's behaviour. Read the relevant
  feature file before changing a context's behaviour, and describe behaviour in docblocks directly rather
  than citing a feature file or scenario.
