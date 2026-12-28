# Changelog

All notable changes to this package are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). What you store is
frozen from `v0.1.0`; [docs/stability.md](docs/stability.md#frozen-from-v010) has the full
list. The PHP API may still break between the betas, and every break is listed here with an
upgrade note. From `v1.0.0` the package follows
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

Each release's notes are written once, in its GitHub release, and added here automatically when the
release is published.

## [Unreleased](https://github.com/joelbutcher/billing-php/compare/v0.2.1...HEAD)

## [v0.2.1](https://github.com/joelbutcher/billing-php/compare/v0.2.0...v0.2.1) - 2026-12-28

### Fixed

- Billing now installs alongside `brick/math` 1.0, which new Laravel applications lock. It accepts `brick/money` `^0.15.1` and `brick/math` `^1.0` as well as the versions it already supported. By @joelbutcher in https://github.com/joelbutcher/billing-php/pull/12

### Upgrading from v0.2.0

No PHP API or stored format changes. If your own code uses `brick/money` or `brick/math` directly, `composer update` may now move you to newer versions, which rename and remove some methods. Require the versions you want in your own `composer.json` to stay where you are.

**Full Changelog**: https://github.com/joelbutcher/billing-php/compare/v0.2.0...v0.2.1

## [v0.2.0](https://github.com/joelbutcher/billing-php/compare/v0.1.2...v0.2.0) - 2026-12-25

The second public beta. Billing's double-entry core now comes from its own package, [`joelbutcher/ledger`](https://github.com/joelbutcher/ledger-php). The PHP API breaks; nothing you have stored does. Read the upgrade note before moving to `^0.2`.

**Nothing stored changes.** Every event name, stored class name, wire name, payload shape, account code and enum value reads and writes as it did in `v0.1.2`, and a test replays streams written by that release byte for byte.

The ledger also brings these behaviours, which apply to billing from this release:

- A repeated source throws `SourceAlreadyPosted`, a `LogicException` that carries the source.
- A reversal made with `JournalEntry::reversedAs()` names the entry it reverses and stores it under a new `reverses` key. Reversals stored earlier read back without it.
- Text that is not valid UTF-8, an identifier included, is refused, and so is an amount that would not read back at its currency's standard scale.
- `AccountType` has a new `Equity` case.

### Upgrade note

**PHP API break, no storage break.** The double-entry core moved to `joelbutcher/ledger` ^0.1. Stored names, wire names, account codes, payloads and enum values are unchanged. Build your serializer and repositories with `BillingClassNames::inflector()`, as before.

- **Moved** (rewrite imports to `JoelButcher\Ledger\…`):
  
  - into `JoelButcher\Ledger\Contracts`: `AccountingPeriod`, `AccountPair`, `AccountReference`, `AccountType`, `ClosedAccountingPeriod`, `Direction`, `JournalEntry`, `JournalLine`, `JournalSide`, `JournalSource`, `JournalSourceType`, `LedgerAggregateRoot`, `LedgerId`, `LedgerRepository`, `TransactionId`, `UnbalancedJournalEntry` and `Provenance`;
  - into `JoelButcher\Ledger\Core`: `AccountCode`, `LedgerPolicy` and `LedgerPostingRules`;
  - into `JoelButcher\Ledger\Core\Events`: `AccountOpened`, `JournalEntryPosted`, `AccountingPeriodClosed` and `TransactionRecorded`;
  - `Infra\Ledger\Ledger` becomes `JoelButcher\Ledger\Infra\Ledger`;
  - `Contracts\Shared\Identifier` and `Contracts\Shared\AggregateRootIdentifier` become `JoelButcher\Ledger\Contracts\Shared\Identifier` and `…\AggregateRootIdentifier`.
  
- **Unchanged FQCN:** everything else, including `Transaction`, `TransactionType`, `TransactionTypeNames`, all 34 types, charts, posting policies, factories, `AgencyPlacement`, `PrincipalTerms`, `ProvenanceType`, `Provider`, `ExternalRef`, `TaxTotal` and `PayloadValues`.
  
- `Provenance::$type` is now a string. Compare with `$provenance->is(ProvenanceType::X)`, or with `ProvenanceType::X->value`. Construction with the enum still works.
  
- `TransactionRecorded::$transaction` is typed with the ledger interface. Narrow it with `instanceof Transaction` to read `externalRef` or `taxes`.
  
- `Billing\Core\Ledger\LedgerEventNames::MAP` now holds only the agency and principal-terms events. Likewise `IdentifierNames::MAP` no longer holds `LedgerId` and `AggregateRootNames::MAP` no longer holds `Ledger`. Use `BillingClassNames::map()`, which still holds every name.
  
- Registry errors come from the ledger. A `catch (UnsupportedTransactionType)` on billing's class no longer catches them: catch `JoelButcher\Ledger\Contracts\UnsupportedTransactionType`. Billing's class still extends it and keeps its two chart refusals (`needsAPrincipalAccount`, `needsSegregatedBanks`). `retiredWireName()` is gone, and the other registry factories are now the ledger's (`unknownWireName()`, `retiredType()`, `unregisteredType()`, `wireNameClaimedByAnotherType()`, `codecRefuses()`), with the ledger's messages.
  
- Some `TransactionTypeNames` refusals now carry the ledger's wording. A type listed twice is "listed more than once in the registration by joelbutcher/billing", and a name held by two types names each type's owner.
  
- A retired wire name now reads back: `TransactionTypeNames::default()->named('adjustment')` returns the `Adjustment` type in `Contracts\Ledger\RetiredTransactionTypes`, where it used to throw. Recording a fact of a retired type is still refused.
  
- `LedgerPolicy::assertCanRecordTransaction()` and `assertCanRecordEntry()` no longer take a source key.
  
- A source posted twice throws `SourceAlreadyPosted`, a `LogicException` with a `source` property. A `catch (LogicException)` still catches it.
  
- `AccountType` has a new `Equity` case. Add it to any exhaustive `match`.
  
- A reversal posted from this release stores a `reverses` key in `billing.ledger.journal_entry_posted`. A projection that reads raw payloads should allow it. Older reversals do not have it.
  
- Ids and other stored text must be valid UTF-8, and an amount must read back at its currency's standard scale, or the ledger refuses it.
  
- New: `BillingClassNames::PREFIX`, `BillingTransactionTypes`, `BillingTransactionCodec`, and `Transaction::id()`, `type()`, `money()`, `occurredAt()` and `amountPerSide()`.
  

### What's Changed

* Build billing's double-entry core on joelbutcher/ledger by @joelbutcher in https://github.com/joelbutcher/billing-php/pull/9
* Point the install instructions at v0.2 by @joelbutcher in https://github.com/joelbutcher/billing-php/pull/10

**Full Changelog**: https://github.com/joelbutcher/billing-php/compare/v0.1.2...v0.2.0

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
