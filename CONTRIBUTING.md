# Contributing

Thanks for helping. This page is the short version; [docs/contributing.md](docs/contributing.md) has
setup, every command and the rules for changing the core in full.

## Issue first

Pull requests are welcome, but unsolicited pull requests without a related issue and discussion may be
closed. Open an issue first, describe the change, and wait for it to be agreed before you write the
code. Link the issue from your pull request with `Closes #N`, `Fixes #N` or `Refs #N`. A pull request
that links no issue is labelled `needs-issue` automatically.

**Search before you file.** Check [open and closed issues](https://github.com/joelbutcher/billing-core-php/issues?q=is%3Aissue)
and [pull requests](https://github.com/joelbutcher/billing-core-php/pulls?q=is%3Apr) first. A duplicate
issue or pull request is closed with a link to the original; add what you know there instead.

The issue templates cover a bug and a feature request. A feature request is about a money flow the core
does not model; read the [design principles](docs/concepts.md#design-principles) first, because commercial
policy (eligibility, expiry, fees, schedules) stays with the consumer and is not added to the core.

## The gate

Every change must pass the full gate locally before you open a pull request:

```bash
composer before-stopping
```

It runs, in order: format check, lint, PHPStan at level max, the unit suite at 100% line coverage, Behat `--strict`, the layering perimeter
and Infection at 100% MSI and 100% covered MSI. None of these is advisory, and CI runs the same gates.

If you run Infection from inside an AI coding agent, set `PAO_DISABLE=1`, or it reports a false 100%.
`composer test:mutation` sets it for you.

## Pull requests

- **CI is the proof.** Every gate runs in CI on your pull request, and it is merged only when every
  required check is green. Run the full gate locally first so CI has nothing to find, but don't paste
  its output into the description. The pull request template has the checklist.
- **One concern per pull request.** Describe the behaviour change, and add an upgrade note for anything
  that breaks the PHP API. The description becomes the release notes.
- **Pull requests are squash-merged.** Keep the title readable as a changelog entry.

## Frozen wire names

Never rename anything the package writes into storage: serialized event names, stored class names,
transaction-type wire names, `ProcessType` values, `PayloadValues` shapes, stored enum values, payload
keys, account codes or id prefixes. Someone else's event store already holds them. Add a new event or
type instead, and give any new payload key a default so older payloads still decode.
[Stability](docs/stability.md) has the full list.

## Fictional names only

Examples, fixtures, tests and docs use made-up names (`acme_lender`, a `LEVY` tax code). Never name
real companies, products or people, even in a comment.

## Reporting a security issue

Do not open a public issue. Follow [SECURITY.md](SECURITY.md).
