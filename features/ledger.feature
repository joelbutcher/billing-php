Feature: Double-entry ledger postings
  The ledger only takes money that has really moved and orders that have really
  been placed. Each one becomes a journal entry that debits one or more accounts
  and credits others by the same amount, so every entry balances in each
  currency. Which accounts an entry uses depends on what happened. An agency,
  which collects money on behalf of others, never books the money it owes them
  as its own income.

  Scenario: Placing an order debits receivables and credits revenue
    Given a merchant ledger
    When order "order-1" is placed for "90.00" GBP
    Then the entry debits "accounts_receivable" with "90.00" GBP
    And the entry credits "revenue" with "90.00" GBP
    And the entry has exactly 2 lines
    And the ledger now holds 0 transactions and 1 journal entry

  Scenario: The tax on an order is owed to the tax authority, not earned
    Given a merchant ledger
    When order "order-2" is placed for "120.00" GBP, including tax:
      | code    | amount |
      | VAT_STD | 20.00  |
    Then the entry debits "accounts_receivable" with "120.00" GBP
    And the entry credits "revenue" with "100.00" GBP
    And the entry credits "tax_liability:VAT_STD" with "20.00" GBP
    And the entry has exactly 3 lines
    And the entry credits exactly "100.00" GBP to income

  Scenario: Each tax rate on an order is owed separately
    Given a merchant ledger
    When order "order-3" is placed for "126.00" GBP, including tax:
      | code    | amount |
      | VAT_STD | 20.00  |
      | VAT_RED | 6.00   |
    Then the entry debits "accounts_receivable" with "126.00" GBP
    And the entry credits "revenue" with "100.00" GBP
    And the entry credits "tax_liability:VAT_STD" with "20.00" GBP
    And the entry credits "tax_liability:VAT_RED" with "6.00" GBP
    And the entry has exactly 4 lines

  Scenario: A discount on the whole order comes off revenue and leaves the tax alone
    Given a merchant ledger
    When a customer places an order for "100.00" GBP plus "20.00" GBP of "VAT_STD", with a "10.00" GBP discount
    Then the entry debits "accounts_receivable" with "110.00" GBP
    And the entry credits "revenue" with "90.00" GBP
    And the entry credits "tax_liability:VAT_STD" with "20.00" GBP
    And the entry has exactly 3 lines
    And the entry points back to the order's placement

  Scenario: A subscription puts its revenue aside to be earned later
    Revenue that is paid for now but earned over time goes to deferred revenue
    when the order is placed, not straight to revenue.

    Given a merchant ledger that defers revenue
    When order "sub-1" is placed for "90.00" GBP
    Then the entry debits "accounts_receivable" with "90.00" GBP
    And the entry credits "deferred_revenue" with "90.00" GBP
    And the entry posts nothing to "revenue"
    And the entry credits exactly "0.00" GBP to income
    And the entry has exactly 2 lines

  Scenario: Deferring revenue does not defer the tax
    Given a merchant ledger that defers revenue
    When order "sub-2" is placed for "120.00" GBP, including tax:
      | code    | amount |
      | VAT_STD | 20.00  |
    Then the entry debits "accounts_receivable" with "120.00" GBP
    And the entry credits "deferred_revenue" with "100.00" GBP
    And the entry credits "tax_liability:VAT_STD" with "20.00" GBP
    And the entry has exactly 3 lines

  Scenario: A real order can defer its revenue
    Given a merchant ledger that defers revenue
    When a customer places an order for "90.00" GBP
    Then the entry credits "deferred_revenue" with "90.00" GBP
    And the entry points back to the order's placement

  Scenario: A captured charge moves the debt into the gateway's clearing account
    Given a merchant ledger
    When a "charge" transaction of "90.00" GBP from provider "stripe" is recorded
    Then the entry debits "gateway_clearing:stripe" with "90.00" GBP
    And the entry credits "accounts_receivable" with "90.00" GBP
    And the ledger now holds 1 transaction and 1 journal entry
    And the entry points back to transaction "txn-1"

  Scenario Outline: A payout goes into the bank account the merchant chose
    Given a merchant ledger that pays out to bank "<bank>"
    When a "payout" transaction of "500.00" GBP from provider "stripe" is recorded
    Then the entry debits "<account>" with "500.00" GBP
    And the entry credits "gateway_clearing:stripe" with "500.00" GBP
    And the ledger now holds 1 transaction and 1 journal entry

    Examples:
      | bank        | account          |
      | ops-account | bank:ops-account |
      | reserve     | bank:reserve     |

  Scenario Outline: A returned fee or a reversed payout posts the other way round
    A gateway can hand a fee back, or take a payout back out of the bank. The
    money then moves between the same two accounts as before, in the opposite
    direction. The amount stays positive. The transaction type says which way
    it goes.

    Given a merchant ledger that pays out to bank "ops-account"
    When a "<type>" transaction of "12.00" GBP from provider "stripe" is recorded
    Then the entry debits "gateway_clearing:stripe" with "12.00" GBP
    And the entry credits "<credit>" with "12.00" GBP
    And the entry has exactly 2 lines
    And the ledger now holds 1 transaction and 1 journal entry

    Examples:
      | type            | credit              |
      | fee_reversal    | gateway_fees:stripe |
      | payout_reversal | bank:ops-account    |

  Scenario: A credit note kept on the customer's balance gives back exactly its tax
    A customer who returns goods can get a credit note for more than they
    still owe. The extra is kept as credit on their balance. The credit
    takes its net amount off income and its tax off the VAT owed from the
    original sale. If the whole amount came off income, the merchant would
    still owe VAT on goods that came back.

    Given a merchant ledger
    When order "order-20" is placed for "120.00" GBP, including tax:
      | code    | amount |
      | VAT_STD | 20.00  |
    And the customer gets a "120.00" GBP credit note for a return, including "20.00" GBP of "VAT_STD", and keeps it on their balance
    Then the entry debits "credit_notes" with "100.00" GBP
    And the entry debits "tax_liability:VAT_STD" with "20.00" GBP
    And the entry credits "customer_balance:internal" with "120.00" GBP
    And the entry has exactly 3 lines
    And the ledger shows "0.00" GBP of "VAT_STD" still owed
    And the ledger now holds 1 transaction and 2 journal entries

  Scenario: A credit note that also charges for a replacement still owes the replacement's tax
    The customer returns a standard-rate item and is charged for a reduced-rate
    replacement. The credit note comes to 70.00 in the customer's favour. The VAT
    on the returned item is given back, but the replacement's VAT was charged
    and is still owed. So the entry takes one rate off what is owed and adds to
    the other.

    Given a merchant ledger
    When order "order-21" is placed for "120.00" GBP, including tax:
      | code    | amount |
      | VAT_STD | 20.00  |
    And a credit note with these lines is kept on the customer's balance:
      | line     | amount | code    | tax   |
      | returned | 120.00 | VAT_STD | 20.00 |
      | charged  | 50.00  | VAT_RED | 5.00  |
    Then the entry debits "credit_notes" with "55.00" GBP
    And the entry debits "tax_liability:VAT_STD" with "20.00" GBP
    And the entry credits "tax_liability:VAT_RED" with "5.00" GBP
    And the entry credits "customer_balance:internal" with "70.00" GBP
    And the entry has exactly 4 lines
    And the ledger shows "0.00" GBP of "VAT_STD" still owed
    And the ledger shows "5.00" GBP of "VAT_RED" still owed
    And the ledger now holds 1 transaction and 2 journal entries

  Scenario: Writing off a debt books it as bad debt
    Giving up on a debt needs its own transaction type. An adjustment debits
    accounts_receivable and credits revenue, so it can only ever add to what the
    customer owes. A write-off debits bad debt instead.

    Given a merchant ledger
    When a "write_off" transaction of "90.00" GBP from provider "stripe" is recorded
    Then the entry debits "bad_debt" with "90.00" GBP
    And the entry credits "accounts_receivable" with "90.00" GBP
    And the entry posts nothing to "revenue"

  Scenario: A wrong entry is corrected by reversing it, never by editing it
    Given a merchant ledger
    When order "order-9" is placed for "120.00" GBP, including tax:
      | code    | amount |
      | VAT_STD | 20.00  |
    And that entry is reversed
    Then the entry credits "accounts_receivable" with "120.00" GBP
    And the entry debits "revenue" with "100.00" GBP
    And the entry debits "tax_liability:VAT_STD" with "20.00" GBP
    And the ledger now holds 0 transactions and 2 journal entries

  Scenario: A reversal dated in a closed period is refused
    Reversing is how a wrong entry is put right, but the reversal has its own
    date. If that date falls in a period whose books are closed, the ledger
    refuses it like any other late entry. The test entries are dated
    15 June 2025.

    Given a merchant ledger
    When order "order-11" is placed for "120.00" GBP
    And the books for "2026-01" are closed at the start of "2026-02-01"
    And that entry is reversed
    Then the ledger refuses the entry with "The ledger is closed through 2026-02-01T00:00:00Z and cannot accept an entry dated 2025-06-15T15:15:00Z."
    And the ledger now holds 0 transactions and 1 journal entry

  Scenario: Closed books do not accept a late entry
    Closing a period signs its books off, so its figures stay the same however
    often they are rebuilt. A late entry belongs in a period that is still open.
    Choosing which one is a judgement for the merchant's accountants, so the
    ledger refuses rather than guessing.

    Given a merchant ledger
    When the books for "2026-01" are closed at the start of "2026-02-01"
    And order "late" is placed for "90.00" GBP on "2026-01-15"
    Then the ledger refuses the entry with "The ledger is closed through 2026-02-01T00:00:00Z and cannot accept an entry dated 2026-01-15T00:00:00Z."
    And the ledger now holds 0 transactions and 0 journal entries

  Scenario: The ledger keeps taking entries after a period is closed
    Given a merchant ledger
    When the books for "2026-01" are closed at the start of "2026-02-01"
    And order "next" is placed for "90.00" GBP on "2026-02-15"
    Then the entry debits "accounts_receivable" with "90.00" GBP
    And the entry credits "revenue" with "90.00" GBP
    And the ledger now holds 0 transactions and 1 journal entry

  Scenario: The same period cannot be closed twice
    Given a merchant ledger
    When the books for "2026-01" are closed at the start of "2026-02-01"
    And the books for "2026-01" are closed at the start of "2026-02-01"
    Then the ledger refuses to close the books with "The ledger is already closed through 2026-02-01T00:00:00Z; a close must move forward."

  Scenario Outline: Credit on a customer's balance is charged to whoever paid for it
    Credit on a customer's balance is money the merchant owes the customer,
    however it arose. What differs is where it came from, and that decides the
    account that is debited. If every credit were debited to receivables, the
    merchant's own costs, such as goodwill, would look like money customers owed.

    Given a merchant ledger
    When a "<source>" credit of "25.00" GBP goes on the customer's balance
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

  Scenario: Each currency can be paid out to a different bank
    Given a merchant ledger that pays each currency out to its own bank:
      | currency | bank          |
      | GBP      | acme_bank_gbp |
      | EUR      | acme_bank_eur |
    When a payout of "500.00" in "GBP" is recorded as "po-gbp"
    And a payout of "300.00" in "EUR" is recorded as "po-eur"
    Then each payout debits its own bank:
      | transaction | account            | amount | currency |
      | po-gbp      | bank:acme_bank_gbp | 500.00 | GBP      |
      | po-eur      | bank:acme_bank_eur | 300.00 | EUR      |
    And the ledger now holds 2 transactions and 2 journal entries

  Scenario: A payout in a currency with no bank is refused rather than sent to the wrong account
    Given a merchant ledger that pays each currency out to its own bank:
      | currency | bank          |
      | GBP      | acme_bank_gbp |
    When a payout of "300.00" in "USD" is recorded as "po-usd"
    Then the ledger refuses the payout with "No payout bank is routed for USD."
    And the ledger now holds 0 transactions and 0 journal entries

  Scenario: An agency never counts money it owes its principal as income
    The agency collects the whole payment but keeps only its fee and commission.
    The rest is owed onward to the principal, the business it sold for.

    Given an agency ledger
    When "100.00" GBP is collected for principal "acme_principal", split as "80.00" GBP owed to them, a "15.00" GBP fee and "5.00" GBP commission
    Then the entry has exactly 4 lines
    And the entry debits "accounts_receivable" with "100.00" GBP
    And the entry credits "principal_creditor:acme_principal" with "80.00" GBP
    And the entry credits "fee_income" with "15.00" GBP
    And the entry credits "commission_income:acme_principal" with "5.00" GBP
    And the entry credits exactly "20.00" GBP to income
    And the entry posts nothing to "revenue"

  Scenario: A real order is posted to the ledger when it is placed
    Given a merchant ledger
    When a customer places an order for "90.00" GBP
    Then the entry debits "accounts_receivable" with "90.00" GBP
    And the entry credits "revenue" with "90.00" GBP
    And the entry points back to the order's placement
    And the ledger now holds 0 transactions and 1 journal entry
