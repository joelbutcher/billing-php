# Replay fixtures from billing v0.1.2

These messages were written by billing **v0.1.2** (tag `v0.1.2`, commit `fc21ce3`), before the double-entry
core moved to `joelbutcher/ledger`. `V012ReplayTest` reads each one back and writes it again through
`BillingClassNames::inflector()`, and requires the same bytes, headers included.

**Never regenerate them from newer code.** They are the record of what v0.1.2 stored. If the test fails,
the new code is wrong.

They were produced by `capture.php.txt`, run against a clean export of the tag with its own `vendor/`:

```bash
git archive v0.1.2 | tar -x -C /tmp/billing-v012
(cd /tmp/billing-v012 && composer install)
php capture.php.txt /tmp/billing-v012 out/
```

- `ledger-stream.jsonl`: one `Ledger` stream. A taxed additional charge, an untaxed fee with a sub-second
  timestamp, a credit note whose breakdown holds a negative (still owed) code, a taxed refund, a
  multi-currency event-backed entry touching all five account types, its reversal, a period close and a
  later untaxed charge.
- `agency-placement-stream.jsonl`: one `AgencyPlacement` booked with two tax codes, one settled by the
  principal, then reversed by a taxed credit note.
- `principal-terms-stream.jsonl`: one `PrincipalTerms` stream electing and then revoking a pass-through.
- `embedded-transactions.jsonl`: `billing.settlement.fee_recorded` (fee and fee reversal),
  `billing.settlement.payout_recorded` (payout and payout reversal) and
  `billing.lender_statement.net_recorded` (`lender_settlement` and `lender_payment`).
