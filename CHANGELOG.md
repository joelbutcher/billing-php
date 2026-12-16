# Changelog

All notable changes to this package are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). What you store is
frozen from `v0.1.0`; [docs/stability.md](docs/stability.md#frozen-from-v010) has the full
list. The PHP API may still break between the betas, and every break is listed here with an
upgrade note. From `v1.0.0` the package follows
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

Each release's notes are written once, in its GitHub release, and added here automatically when the
release is published.

## [Unreleased](https://github.com/joelbutcher/billing-php/compare/v0.1.2...HEAD)

## [v0.1.2](https://github.com/joelbutcher/billing-php/compare/v0.1.1...v0.1.2) - 2026-12-16

### What's Changed

* Fix withdrawals and remittances on brick/money 0.10 by @joelbutcher in https://github.com/joelbutcher/billing-php/pull/7

**Full Changelog**: https://github.com/joelbutcher/billing-php/compare/v0.1.1...v0.1.2

## [v0.1.1](https://github.com/joelbutcher/billing-php/compare/v0.1.0...v0.1.1) - 2026-12-16

### What's Changed

* Point the docs to the beta Laravel adapter by @joelbutcher in https://github.com/joelbutcher/billing-php/pull/6

**Full Changelog**: https://github.com/joelbutcher/billing-php/compare/v0.1.0...v0.1.1

## v0.1.0 - 2026-12-14

The first public beta of `joelbutcher/billing`: a framework-agnostic, event-sourced billing core for PHP 8.4 and 8.5, built on EventSauce.

- Nine bounded contexts: Ordering, Payments, Refunds, Allocation, CustomerBalance, Ledger, Financing, Settlement and Process.
- What you store is frozen from this release: event names and payloads, stored class names, transaction-type wire names and saga type names. See [Stability](https://github.com/joelbutcher/billing-php/blob/v0.1.0/docs/stability.md).
- The PHP API may still change between betas. Each break will come with an upgrade note.

### What's Changed

* Take in a lender's statement line by line by @joelbutcher in https://github.com/joelbutcher/billing-php/pull/2
* Stop saying no release is tagged by @joelbutcher in https://github.com/joelbutcher/billing-php/pull/3
* Push the changelog with a deploy key by @joelbutcher in https://github.com/joelbutcher/billing-php/pull/4
* Rewrite Behat scenarios in plain English by @joelbutcher in https://github.com/joelbutcher/billing-php/pull/5

### New Contributors

* @joelbutcher made their first contribution in https://github.com/joelbutcher/billing-php/pull/2

**Full Changelog**: https://github.com/joelbutcher/billing-php/commits/v0.1.0
