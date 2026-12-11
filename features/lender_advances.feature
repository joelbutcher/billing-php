Feature: Lender advances
  A lender pays the business for one or more orders, and the core records the
  money that moves between them: the advance itself, the commission the lender
  pays and takes back, and money that goes back to the lender. Whatever credit
  agreement sits behind it is yours. Every amount is the lender's figure; the
  core checks it adds up and refuses what the advance cannot hold.

  Scenario: An advance posts a lender advance provenanced to it
    When lender "acme_lender" advances "900.00" GBP for order "order-1"
    Then the advance has produced a "lender_advance" transaction of "900.00" GBP
    And every transaction the advance produced is provenanced to it
    And the advance posts to "lender_clearing:acme_lender"

  Scenario: An advance whose reference names another lender is refused
    The reference's provider picks the clearing account a posting reaches, so an
    advance from "acme_lender" under another lender's reference would move money
    on that lender's account.

    When lender "acme_lender" advances "900.00" GBP for order "order-1" under a reference from "other_lender"
    Then the advance is refused because "the advance is from acme_lender"
    And no advance has been opened

  Scenario: A refund to the lender posts its tax and is capped at the advance
    Given lender "acme_lender" advances "900.00" GBP for order "order-1"
    When "600.00" GBP of the advance, "100.00" GBP of it "VAT", is refunded to the lender
    Then the advance has produced a "refund_to_lender" transaction of "600.00" GBP
    And the refund to the lender relieves "100.00" GBP of "VAT"
    When "300.01" GBP more of the advance is refunded to the lender
    Then the advance is refused because "would give back more than the GBP 900.00 advanced"
    And the advance has produced 2 transactions

  Scenario: A clawback is recorded through its command
    Given lender "acme_lender" advances "900.00" GBP for order "order-1"
    When the lender's clawback of "400.00" GBP of the advance is handled as a command
    Then the advance records "billing.lender_advance.clawback_recorded"
    And the advance has produced a "advance_clawback" transaction of "400.00" GBP

  Scenario: A clawback beyond what remains of the advance is refused
    Recourse is between you and the lender. However a clawback comes about, it can
    take back no more of the advance than is left.

    Given lender "acme_lender" advances "900.00" GBP for order "order-1"
    And the lender's clawback of "400.00" GBP of the advance is handled as a command
    When the lender's clawback of "500.01" GBP of the advance is handled as a command
    Then the advance is refused because "would give back more than the GBP 900.00 advanced"
    And the advance has produced 2 transactions

  Scenario: Clawbacks and refunds to the lender together are capped at the advance
    Given lender "acme_lender" advances "900.00" GBP for order "order-1"
    And the lender's clawback of "400.00" GBP of the advance is handled as a command
    When "500.00" GBP more of the advance is refunded to the lender
    Then the advance has produced a "refund_to_lender" transaction of "500.00" GBP
    When "0.01" GBP more of the advance is refunded to the lender
    Then the advance is refused because "GBP 900.00 has gone back already"

  Scenario: Commission is recorded as the lender states it
    Given lender "acme_lender" advances "900.00" GBP for order "order-1"
    When the lender pays "315.00" GBP of commission on the advance
    Then the advance has produced a "commission" transaction of "315.00" GBP

  Scenario: Commission taken back is capped at the commission received
    Given lender "acme_lender" advances "900.00" GBP for order "order-1"
    And the lender pays "100.00" GBP of commission on the advance
    When the lender takes back "70.00" GBP of its commission on the advance
    Then the advance has produced a "commission_clawback" transaction of "70.00" GBP
    When the lender takes back "30.01" GBP of its commission on the advance
    Then the advance is refused because "cannot exceed the GBP 100.00 of commission recorded"

  Scenario: A lender fact received twice under one reference is recorded once
    The lender can send the same fact again, and a retry reaches the core with a new
    transaction id, so the reference is what says it is the same fact.

    Given lender "acme_lender" advances "900.00" GBP for order "order-1"
    And the lender's clawback of "400.00" GBP under reference "CLW-1" is recorded
    When the lender's clawback of "400.00" GBP under reference "CLW-1" is recorded again
    Then the advance has produced 2 transactions

  Scenario: A reference reused for a different figure is refused
    Given lender "acme_lender" advances "900.00" GBP for order "order-1"
    And the lender's clawback of "400.00" GBP under reference "CLW-1" is recorded
    When the lender's clawback of "450.00" GBP under reference "CLW-1" is recorded again
    Then the advance is refused because "CLW-1 was already recorded as GBP 400.00"
    And the advance has produced 2 transactions

  Scenario: A reference reused for a different kind of fact is refused
    Given lender "acme_lender" advances "900.00" GBP for order "order-1"
    And the lender's clawback of "400.00" GBP under reference "CLW-1" is recorded
    When "400.00" GBP of the advance is refunded to the lender under reference "CLW-1"
    Then the advance is refused because "CLW-1 was already recorded as a clawback"
    And the advance has produced 2 transactions

  Scenario: An early ending splits the lender's figure into the undone sale and what is owed again
    The lender takes back one figure. The part that undoes the sale goes back as a refund
    to the lender, relieving its tax, and the rest is clawed back, owed again by the customer.

    Given lender "acme_lender" advances "900.00" GBP for order "order-1"
    When the lender ends the agreement early, taking back "500.00" GBP under reference "END-1" because it was "cancelled":
      | part       | amount | VAT   |
      | undone     | 300.00 | 50.00 |
      | owed again | 200.00 |       |
    Then the advance has produced a "refund_to_lender" transaction of "300.00" GBP
    And the refund to the lender relieves "50.00" GBP of "VAT"
    And the advance has produced a "advance_clawback" transaction of "200.00" GBP

  Scenario: An early ending whose parts do not add up to the lender's figure is refused
    Given lender "acme_lender" advances "900.00" GBP for order "order-1"
    When the lender ends the agreement early, taking back "500.00" GBP with "300.00" GBP undone and "150.00" GBP owed again
    Then the advance is refused because "the parts add up to GBP 450.00, not the lender's GBP 500.00"
    And the advance has produced 1 transaction

  Scenario: Paying the lender what the business owes clears the lender's balance
    Given lender "acme_lender" advances "900.00" GBP for order "order-1"
    And lender "acme_lender" settles "900.00" GBP into the bank under statement "STMT-2026-10"
    And "600.00" GBP more of the advance is refunded to the lender
    Then the business owes lender "acme_lender" "600.00" GBP
    When the business pays lender "acme_lender" "600.00" GBP under statement "STMT-2026-11"
    Then the ledger has a "lender_payment" transaction of "600.00" GBP
    And it posts "Dr lender_clearing:acme_lender / Cr bank:main"
    And the business owes lender "acme_lender" "0.00" GBP

  Scenario Outline: A lender statement is booked by which way its net went
    When lender "acme_lender"'s statement "STMT-2026-11" nets to "<net>" GBP
    Then <outcome>

    Examples:
      | net     | outcome                                                                    |
      | 855.00  | the ledger has a "lender_settlement" transaction of "855.00" GBP           |
      | -150.00 | the ledger has a "lender_payment" transaction of "150.00" GBP              |
      | 0.00    | no transaction is recorded and the statement is flagged as netting to zero |
