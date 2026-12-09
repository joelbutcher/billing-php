Feature: Double-entry ledger postings
  Only confirmed money-movement facts and referenced domain events reach the
  ledger. Every journal entry balances to zero per currency; the default
  posting policy picks each transaction's debit and credit accounts; the
  agency preset guarantees amounts owed onward never land in income.
  Every assertion below reads back from the persisted event stream.

  Scenario: Placing an order posts receivable against revenue
    Given an open ledger with the merchant chart
    When an order placement of "90.00" GBP is journalled from event "order-1.placed"
    Then the entry debits "accounts_receivable" with "90.00" GBP
    And the entry credits "revenue" with "90.00" GBP
    And the entry has exactly 2 lines
    And the ledger stream records 0 transactions and 1 posted journal entry

  Scenario: A taxed placement splits net revenue from the tax owed to the authority
    Given an open ledger with the merchant chart
    When an order placement of "120.00" GBP is journalled from event "order-2.placed" with tax:
      | code    | amount |
      | VAT_STD | 20.00  |
    Then the entry debits "accounts_receivable" with "120.00" GBP
    And the entry credits "revenue" with "100.00" GBP
    And the entry credits "tax_liability:VAT_STD" with "20.00" GBP
    And the entry has exactly 3 lines
    And the income credited totals exactly "100.00" GBP

  Scenario: A mixed-rate basket owes each tax code its own liability
    Given an open ledger with the merchant chart
    When an order placement of "126.00" GBP is journalled from event "order-3.placed" with tax:
      | code    | amount |
      | VAT_STD | 20.00  |
      | VAT_RED | 6.00   |
    Then the entry debits "accounts_receivable" with "126.00" GBP
    And the entry credits "revenue" with "100.00" GBP
    And the entry credits "tax_liability:VAT_STD" with "20.00" GBP
    And the entry credits "tax_liability:VAT_RED" with "6.00" GBP
    And the entry has exactly 4 lines

  Scenario: An order-level discount comes off revenue and never off the tax
    Given an open ledger with the merchant chart
    When a placed order of "100.00" GBP plus "20.00" GBP of "VAT_STD" tax, discounted by "10.00" GBP, has its placement journalled
    Then the entry debits "accounts_receivable" with "110.00" GBP
    And the entry credits "revenue" with "90.00" GBP
    And the entry credits "tax_liability:VAT_STD" with "20.00" GBP
    And the entry has exactly 3 lines
    And the posted journal source references the order's placement event

  Scenario: A subscription defers its revenue instead of recognising it at placement
    Given an open ledger with the merchant chart deferring revenue recognition
    When an order placement of "90.00" GBP is journalled from event "sub-1.placed"
    Then the entry debits "accounts_receivable" with "90.00" GBP
    And the entry credits "deferred_revenue" with "90.00" GBP
    And no entry line touches "revenue"
    And the income credited totals exactly "0.00" GBP
    And the entry has exactly 2 lines

  Scenario: Deferring the revenue never defers the tax
    Given an open ledger with the merchant chart deferring revenue recognition
    When an order placement of "120.00" GBP is journalled from event "sub-2.placed" with tax:
      | code    | amount |
      | VAT_STD | 20.00  |
    Then the entry debits "accounts_receivable" with "120.00" GBP
    And the entry credits "deferred_revenue" with "100.00" GBP
    And the entry credits "tax_liability:VAT_STD" with "20.00" GBP
    And the entry has exactly 3 lines

  Scenario: An order placed by the production Ordering aggregate can defer its revenue
    Given an open ledger with the merchant chart deferring revenue recognition
    When a placed order worth "90.00" GBP has its placement journalled to the ledger
    Then the entry credits "deferred_revenue" with "90.00" GBP
    And the posted journal source references the order's placement event

  Scenario: A captured charge posts gateway clearing against receivable
    Given an open ledger with the merchant chart
    When a "charge" transaction of "90.00" GBP from provider "stripe" is recorded
    Then the entry debits "gateway_clearing:stripe" with "90.00" GBP
    And the entry credits "accounts_receivable" with "90.00" GBP
    And the ledger stream records 1 transaction and 1 posted journal entry
    And the posted journal source is the transaction "txn-1"

  Scenario Outline: A payout posts to its configured bank account
    Given an open ledger with the merchant chart and payout bank "<bank>"
    When a "payout" transaction of "500.00" GBP from provider "stripe" is recorded
    Then the entry debits "<account>" with "500.00" GBP
    And the entry credits "gateway_clearing:stripe" with "500.00" GBP
    And the ledger stream records 1 transaction and 1 posted journal entry

    Examples:
      | bank        | account          |
      | ops-account | bank:ops-account |
      | reserve     | bank:reserve     |

  Scenario Outline: A returned fee and a reversed payout post their forward pair the other way round
    A gateway handing a fee back, or pulling a payout back out of the bank,
    moves money between the same two accounts as the fee or the payout did,
    in the opposite direction. The amount stays positive; the type carries the
    direction.

    Given an open ledger with the merchant chart and payout bank "ops-account"
    When a "<type>" transaction of "12.00" GBP from provider "stripe" is recorded
    Then the entry debits "gateway_clearing:stripe" with "12.00" GBP
    And the entry credits "<credit>" with "12.00" GBP
    And the entry has exactly 2 lines
    And the ledger stream records 1 transaction and 1 posted journal entry

    Examples:
      | type            | credit              |
      | fee_reversal    | gateway_fees:stripe |
      | payout_reversal | bank:ops-account    |

  Scenario: A taxed credit note credited to the customer balance relieves exactly its tax
    A return that nets a credit-note document below zero raises the excess as
    customer credit, carrying the tax inside it. Credited to the balance, that
    credit reverses only its net against income and hands the tax back out of
    the liability the original sale raised. Posted gross instead, it
    would leave the tax owed on goods that came back.

    Given an open ledger with the merchant chart
    When an order placement of "120.00" GBP is journalled from event "order-20.placed" with tax:
      | code    | amount |
      | VAT_STD | 20.00  |
    And a credit note returning "-120.00" GBP including "-20.00" GBP of "VAT_STD" tax is credited to the customer balance
    Then the entry debits "credit_notes" with "100.00" GBP
    And the entry debits "tax_liability:VAT_STD" with "20.00" GBP
    And the entry credits "customer_balance:internal" with "120.00" GBP
    And the entry has exactly 3 lines
    And across the ledger "tax_liability:VAT_STD" nets to "0.00" GBP
    And the ledger stream records 1 transaction and 2 posted journal entries

  Scenario: A credit that outweighs a differently-taxed charge still owes that charge's tax
    A return of a standard-rated item that also charges a reduced-rate
    replacement nets below zero. The credit relieves the returned item's tax,
    but the replacement's tax was charged and is still owed: it travels on the
    credit as a negative code. Credited to the balance, the entry relieves the
    one code and raises the other, so each side moves the gross plus the tax
    still owed, and the ledger records exactly the posting its policy builds.

    Given an open ledger with the merchant chart
    When an order placement of "120.00" GBP is journalled from event "order-21.placed" with tax:
      | code    | amount |
      | VAT_STD | 20.00  |
    And a credit note with these lines is credited to the customer balance:
      | gross   | code    | tax    |
      | -120.00 | VAT_STD | -20.00 |
      | 50.00   | VAT_RED | 2.38   |
    Then the entry debits "credit_notes" with "52.38" GBP
    And the entry debits "tax_liability:VAT_STD" with "20.00" GBP
    And the entry credits "tax_liability:VAT_RED" with "2.38" GBP
    And the entry credits "customer_balance:internal" with "70.00" GBP
    And the entry has exactly 4 lines
    And across the ledger "tax_liability:VAT_STD" nets to "0.00" GBP
    And across the ledger "tax_liability:VAT_RED" nets to "-2.38" GBP
    And the ledger stream records 1 transaction and 2 posted journal entries

  Scenario: A dunning sequence terminates in a bad-debt write-off
    Giving up on a debt needs its own transaction type: an adjustment posts
    Dr accounts_receivable / Cr revenue and can only ever increase what is
    owed, so a write-off debits bad debt instead.

    Given an open ledger with the merchant chart
    When a "write_off" transaction of "90.00" GBP from provider "stripe" is recorded
    Then the entry debits "bad_debt" with "90.00" GBP
    And the entry credits "accounts_receivable" with "90.00" GBP
    And no entry line touches "revenue"

  Scenario: A mis-posted entry is corrected by a reversing journal, never by amendment
    Given an open ledger with the merchant chart
    When an order placement of "120.00" GBP is journalled from event "order-9.placed" with tax:
      | code    | amount |
      | VAT_STD | 20.00  |
    And that entry is reversed under event "order-9.placement-reversed"
    Then the entry credits "accounts_receivable" with "120.00" GBP
    And the entry debits "revenue" with "100.00" GBP
    And the entry debits "tax_liability:VAT_STD" with "20.00" GBP
    And the ledger stream records 0 transactions and 2 posted journal entries

  Scenario: A reversal into a closed period is refused, not silently swallowed
    A reversing journal is the documented remedy for a mis-posted entry that
    belongs to a closed period — but the reversal itself is dated, and a closed
    period refuses it exactly as it would any other late fact. The refusal
    step mirrors the placement step's Result-branching, so this case has
    to fail loudly rather than assert against the original, unreversed entry.

    Given an open ledger with the merchant chart
    When an order placement of "120.00" GBP is journalled from event "order-11.placed"
    And the accounting period "2026-01" is closed at "2026-02-01T00:00" UTC
    And that entry is reversed under event "order-11.placement-reversed"
    Then the ledger refuses the posting with "The ledger is closed through 2026-02-01T00:00Z and cannot accept an entry dated 2025-06-15T15:15Z."
    And the ledger stream records 0 transactions and 1 posted journal entry

  Scenario: A closed period will not accept a late fact
    Closing signs the books off, so the numbers a period was closed with stay
    reproducible by replaying to the close. A late fact belongs in an
    open period, and which one is an accounting judgement the core has no
    standing to make — so it refuses rather than guessing.

    Given an open ledger with the merchant chart
    When the accounting period "2026-01" is closed at "2026-02-01T00:00" UTC
    And an order placement of "90.00" GBP dated "2026-01-15T00:00" UTC is journalled from event "late.placed"
    Then the ledger refuses the posting with "The ledger is closed through 2026-02-01T00:00Z and cannot accept an entry dated 2026-01-15T00:00Z."
    And the ledger stream records 0 transactions and 0 posted journal entries

  Scenario: Closing a period does not stop the ledger
    Given an open ledger with the merchant chart
    When the accounting period "2026-01" is closed at "2026-02-01T00:00" UTC
    And an order placement of "90.00" GBP dated "2026-02-15T00:00" UTC is journalled from event "next.placed"
    Then the entry debits "accounts_receivable" with "90.00" GBP
    And the entry credits "revenue" with "90.00" GBP
    And the ledger stream records 0 transactions and 1 posted journal entry

  Scenario: Closes run forward and are never repeated
    Given an open ledger with the merchant chart
    When the accounting period "2026-01" is closed at "2026-02-01T00:00" UTC
    And the accounting period "2026-01" is closed at "2026-02-01T00:00" UTC
    Then the ledger refuses the close with "The ledger is already closed through 2026-02-01T00:00Z; a close must move forward."

  Scenario Outline: A balance credit posts against whoever funded it
    The stored balance is a liability to the customer whichever way the credit
    arose, so the CreditSource decides the debit side and nothing else does.
    Posting every credit against receivables would leave the business's own
    costs sitting in what customers owed.

    Given an open ledger with the merchant chart
    When a balance credit of "25.00" GBP from source "<source>" is recorded
    Then the entry debits "<debit>" with "25.00" GBP
    And the entry credits "customer_balance:internal" with "25.00" GBP
    And the entry has exactly 2 lines

    Examples:
      | source            | debit               |
      | overpayment       | accounts_receivable |
      | prepayment        | accounts_receivable |
      | goodwill          | goodwill_credits    |
      | credit_note       | credit_notes        |
      | refund_to_balance | refunds             |

  Scenario: One ledger pays out to a different bank for each currency
    Given an open ledger with the merchant chart routing payouts by currency:
      | currency | bank          |
      | GBP      | acme_bank_gbp |
      | EUR      | acme_bank_eur |
    When a payout of "500.00" in "GBP" is recorded as "po-gbp"
    And a payout of "300.00" in "EUR" is recorded as "po-eur"
    Then each payout debits its own bank:
      | transaction | account            | amount | currency |
      | po-gbp      | bank:acme_bank_gbp | 500.00 | GBP      |
      | po-eur      | bank:acme_bank_eur | 300.00 | EUR      |
    And the ledger stream records 2 transactions and 2 posted journal entries

  Scenario: A payout in an unrouted currency is refused rather than paid into the wrong account
    Given an open ledger with the merchant chart routing payouts by currency:
      | currency | bank          |
      | GBP      | acme_bank_gbp |
    When a payout of "300.00" in "USD" is recorded as "po-usd"
    Then the ledger refuses the payout with "No payout bank is routed for USD."
    And the ledger stream records 0 transactions and 0 posted journal entries

  Scenario: Money owed onward to a principal never lands in income
    Given an open ledger with the agency chart
    When a collected payment of "100.00" GBP for principal "acme_principal" is journalled as "80.00" GBP owed onward, "15.00" GBP fee and "5.00" GBP commission
    Then the entry has exactly 4 lines
    And the entry debits "accounts_receivable" with "100.00" GBP
    And the entry credits "principal_creditor:acme_principal" with "80.00" GBP
    And the entry credits "fee_income" with "15.00" GBP
    And the entry credits "commission_income:acme_principal" with "5.00" GBP
    And the income credited totals exactly "20.00" GBP
    And no entry line touches "revenue"

  Scenario: An order placed by the production Ordering aggregate journals its placement
    Given an open ledger with the merchant chart
    When a placed order worth "90.00" GBP has its placement journalled to the ledger
    Then the entry debits "accounts_receivable" with "90.00" GBP
    And the entry credits "revenue" with "90.00" GBP
    And the posted journal source references the order's placement event
    And the ledger stream records 0 transactions and 1 posted journal entry
