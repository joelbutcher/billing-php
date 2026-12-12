# Handoff: guardrails for AI-written contributions

Date: 2026-12-10. Status: **planned, nothing implemented yet.**

## Why this exists

`joelbutcher/billing-core-php` is open source and expects a lot of pull requests written with AI coding
agents. The test gates are already strict (see `AGENTS.md` and `docs/contributing.md`): 100% line
coverage and 100% mutation score on `src/Contracts` and `src/Core`, PHPStan at level max, the mago
layering perimeter and Behat `--strict`. Run them all with `composer before-stopping`.

The AI-specific risks are not covered by those gates:

1. **Gate weakening.** An agent that can't pass a gate edits the gate (adds suppressions, loosens
   config, deletes tests) instead of the code.
2. **Self-consistent breaks of stored contracts.** Renames of what is written to storage that every
   current test accepts, because the code and its test change together.
3. **Fabricated claims.** Gate summaries pasted into pull request descriptions, and docs that don't
   match the code.
4. **Volume.** Many unsolicited pull requests.

Before starting, read `AGENTS.md` (the project instructions), `docs/contributing.md`, `docs/stability.md`
and `CONTRIBUTING.md`.

## What exists today (checked 2026-12-10)

- **Agent instructions.** `AGENTS.md` holds the project instructions. It was written as `CLAUDE.md`
  and renamed, so it still starts with `# CLAUDE.md` and "This file provides guidance to Claude Code".
  There is no `CLAUDE.md`. `AGENTS.md` is `export-ignore`d in `.gitattributes`, so it never ships to
  consumers.
- **`.gitignore` ignores all of `/.claude`**, so no shared Claude Code settings can be committed.
- **Suppressions.** There are none in `src/`. Tests have exactly 6 `// @phpstan-ignore argument.type`
  comments, each passing an empty string on purpose to test a guard:
  - `tests/Unit/Ledger/DefaultChartOfAccountsTest.php`: 4
  - `tests/Unit/Ledger/SegregatedAgencyChartOfAccountsTest.php`: 1
  - `tests/Unit/Ledger/JournalSourceTest.php`: 1

  There are no `@codeCoverageIgnore`, `@infection-ignore` or mago suppressions, and no PHPStan
  `ignoreErrors` or baseline.
- **Serialization tests mostly round-trip.** Most of them encode an event and decode it again with
  the same code (for example `tests/Contract/Payments/PaymentEventSerializationTest.php`). If a
  payload key is renamed on both sides, they still pass. About 20 tests decode hand-written payloads
  (`grep -rn "fromPayload(\[" tests`), in `tests/Unit/Payments/PaymentsEventsTest.php`,
  `tests/Unit/Ordering/OrderEventsSerializationTest.php`,
  `tests/Unit/CustomerBalance/*EventsTest.php` and `tests/Unit/Ledger/AgencyPlacementEventsTest.php`,
  but they are not a complete, frozen set.
- **Tests that pin names:**
  - `tests/Contract/EventSauce/StoredClassNamesTest.php`
  - `tests/Contract/Ledger/TransactionTypeWireNamesTest.php`
  - `tests/Examples/EventNameCatalogueTest.php` (pins the code to `docs/reference/`, so renaming in
    both places passes)
- **CI** (`.github/workflows/`):
  - `code-quality.yml`: format, lint, PHPStan, the perimeter, PHPUnit with coverage on PHP 8.4 and
    8.5, and Behat
  - `core-ci.yml`: the framework-free run, plus mutation testing on 8.5
  - `update-changelog.yml`

  Nothing compares a pull request with its base branch.
- **`.github/CODEOWNERS`** has `* @joelbutcher`, plus explicit lines for `/tools/`, `/.github/` and
  `/tests/Tooling/`.
- **`.github/PULL_REQUEST_TEMPLATE.md`** asks contributors to paste a gate summary (the last line of
  each gate). That is self-reported, so an agent can make it up.
- **Issue-first policy.** `CONTRIBUTING.md` requires an issue before a pull request, but nothing
  enforces it.
- **This working copy (`billing-copy`) is not a git repository.** Anything that compares with `main`
  can't be exercised end to end here. Test the comparison logic with fixtures, the way
  `tests/Tooling/CheckMutationEscapesTest.php` tests `tools/check-mutation-escapes.php`.

## Tasks, in priority order

Do 1 and 2 first: they cover the damage that lasts. A broken stored name stays in consumers' event
stores forever.

### 1. Stop changes to stored names and payloads that the tests can't see

**1a. A set of stored payloads to test against.**
- Add one JSON fixture per event in every `{Context}EventNames::MAP`. Each holds the
  serialized message (headers plus payload) exactly as the current code stores it.
- Pick a location such as `tests/Contract/StoredPayloads/{context}/{event-name}.json`.
- Add a Contract test that decodes every fixture with the current inflector and serializer and
  asserts the event class.
- Add a completeness test: every name in every MAP has a fixture, so a new event can't skip one.
- Where an event has `Option`/default fields (a payload key with a default for older payloads), add
  extra fixtures without the optional keys.
- Generate the first set with a script, then check that each payload matches `docs/stability.md`.

**1b. Fixtures may only be added.**
- Write a `tools/` script and a CI job that fail when a pull request changes or deletes an existing
  file under the fixtures directory (`git diff --name-status origin/<base>...HEAD`, statuses
  `M`/`D`/`R`).
- Pin the script's pass and fail cases in `tests/Tooling/`, following the
  `CheckMutationEscapesTest` pattern.

**1c. No stored name may disappear.**
- Write a `tools/` script and a CI job that extract the names from every `*EventNames::MAP`,
  `TransactionTypeNames::default()`, the `ProcessType` cases, `IdentifierNames::MAP` and
  `AggregateRootNames::MAP` on the base and on the head, and fail when any name is removed.
  Additions are allowed.
- A simple approach is a small PHP script that autoloads each checkout and dumps the names as JSON.
- Pin it in `tests/Tooling/`.

**Done when:**
- renaming one payload key, one event name or one transaction-type wire name in a test branch fails CI;
- the unchanged code passes;
- all of `composer before-stopping` passes.

### 2. Flag any weakening of the gates in CI

Add a `tools/check-gate-integrity.php` script, run as a CI job on `pull_request` against the base
branch. It fails when the diff:
- **adds a suppression in `src/`:** `@phpstan-ignore`, `@codeCoverageIgnore`,
  `@infection-ignore-all`, `@mago-expect` or `@mago-ignore`;
- **adds a suppression in `tests/`, `examples/` or `features/`** other than
  `@phpstan-ignore argument.type`, the one form already in use;
- **touches gate configuration:** `phpstan*.neon*`, `phpunit*.xml.dist`, `infection.json5`,
  `mago.toml`, `behat.yml.dist`, `tools/`, `tests/Tooling/`, the `scripts` block of `composer.json`
  or `.github/`.

A maintainer-applied label (for example `gate-change-approved`) lets the job pass. Read the label
from the pull request event, not from anything the contributor can edit.

Also consider failing when a pull request deletes test methods or test files. Make that a warning,
not a failure, because refactors do this legitimately.

Pin the script's cases in `tests/Tooling/`.

**Done when:** a test branch that adds `// @phpstan-ignore` in `src/`, or changes `--min-msi`,
fails the job, and the same branch passes once the label is applied.

### 3. Make CI the proof, not the pasted gate summary

These are GitHub settings, done by the maintainer, so **write instructions rather than changing
anything**:
- Branch protection on `main`: require every job in `code-quality.yml` and `core-ci.yml` (including
  `Mutation (PHP 8.5, 100% MSI)`) and the new jobs from tasks 1 and 2, and require code-owner review.
- Actions: require approval before workflows run for first-time contributors.

In the repo:
- Reword `.github/PULL_REQUEST_TEMPLATE.md` so CI is the authority. Either remove the pasted gate
  summary or label it optional.
- Update the "Include a gate summary" bullet in `CONTRIBUTING.md` and the matching text in
  `docs/contributing.md` to match.

### 4. Fix the agent instructions

**In `AGENTS.md`:**
- Replace the `# CLAUDE.md` heading and the "guidance to Claude Code" line with neutral wording,
  since contributors use several different agents.
- Add a **"Never weaken the gate"** section:
  - no suppressions;
  - no edits to thresholds, gate config or `tools/`;
  - no deleting or loosening tests or assertions to make a gate pass;
  - if the gate can't pass, stop and explain in the pull request instead of working around it.
- Add a short **"Before you finish"** checklist:
  - the registration rules (event MAP, stored payload fixture from task 1, `IdentifierNames`,
    `AggregateRootNames`, `TransactionTypeNames`, `docs/reference/`);
  - `thenFailsWith` with a message substring;
  - the full `composer before-stopping` with `PAO_DISABLE=1` for Infection.
- Remove the duplicate trailing `.` after the `guard-wrapper:` line.

**New files:**
- Add a one-line `CLAUDE.md` containing `@AGENTS.md`, and add `/CLAUDE.md export-ignore` to
  `.gitattributes`.

### 5. Share Claude Code settings in the repo

- In `.gitignore`, replace `/.claude` with `/.claude/settings.local.json`. Keep any other local-only
  paths ignored.
- Add `.claude/settings.json`, and `/.claude export-ignore` in `.gitattributes`, with:
  - **After every edit to a `.php` file** (a `PostToolUse` hook on `Edit|Write`): run
    `vendor/bin/mago fmt` on that file.
  - **When the agent finishes** (a `Stop` hook): run the fast checks only:
    - `composer format:check`
    - `composer lint`
    - `composer test:types`
    - `XDEBUG_MODE=off vendor/bin/phpunit -c phpunit.core.xml.dist`

    Do **not** run full `before-stopping` here: mutation testing is too slow for every stop. Report
    failures back to the agent so it fixes them.
  - **Permissions:** an `ask` rule (not `deny`, so maintainers can still work) for `Edit`/`Write` on
    every gate-config path listed in task 2.

Use the `update-config` skill for the exact settings.json hook and permission syntax.

This only helps contributors who use Claude Code. Tasks 1 to 3 are the real protection.

### 6. Control the volume of pull requests

- Add a workflow that, on `pull_request` `opened`/`edited`, checks the body for a linked issue
  (`Closes #N`, `Fixes #N` or `Refs #N`). Without one, it labels the pull request `needs-issue` and
  comments with a link to `CONTRIBUTING.md#issue-first`. Labelling is safer than auto-closing; ask
  the maintainer before auto-closing.
- Add to the pull request template: "Was an AI coding agent used? What did you check yourself,
  beyond the gates?"

### 7. An AI review on each pull request (optional, last)

An automated review (for example the Claude Code GitHub Action) with a project-specific prompt
covering the rules no test can check:
- nothing throws after `recordThat()`;
- decisions live in Core policies, not in aggregates;
- static factories guard before `new self(...)`;
- names in code, tests and docs are fictional (see `CONTRIBUTING.md#fictional-names-only`);
- docblocks match what the code does;
- docs and examples are updated with behaviour changes.

It is advisory, never a required check.

## Gotchas for whoever picks this up

- **Set `PAO_DISABLE=1` whenever you run Infection directly**, or it reports a false 100% inside an
  agent. `composer test:mutation` sets it for you.
- **Coverage is measured across the whole run.** A filtered `composer test:unit` always fails. Iterate
  with `XDEBUG_MODE=off vendor/bin/phpunit -c phpunit.core.xml.dist --filter …`, then finish with the
  unfiltered run.
- **Mutation testing covers only `src/Contracts` and `src/Core`.** It doesn't cover `tools/`, but
  `tests/Tooling/` is in the PHPUnit suites, so add tooling tests there.
- **The perimeter.** New `tools/` scripts are outside the namespaced perimeter. Anything added under
  `src/` must follow the layering in `mago.toml`.
- **Local notes and the docs link test.** Markdown under `docs/` is link-checked by
  `tests/Examples/DocumentationLinksTest.php`, except for dated notes (`docs/YYYY-MM-DD-*.md`) and
  `*-plan.md`. That is why this file is named the way it is. Don't link to it from published docs.
- **Fictional names only** in any fixtures, tests or examples you add.
- **One concern per pull request.** Each task above should be its own pull request.
