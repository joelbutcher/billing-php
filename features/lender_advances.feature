Feature: Lender advances
  A lender pays the business up front for one or more orders, and the customer
  repays the lender over time. The core records the money that moves between
  the business and the lender: the advance itself, the commission the lender
  pays the business and may take back, and money that goes back to the lender.
  The credit agreement behind it is between you and the lender.

  Every amount is the lender's own figure. The core checks the figures add up,
  and refuses anything that would give back more than was advanced.

  Scenario: An advance is recorded against the lender's account
    When lender "acme_lender" advances "1000.00" GBP for order "order-1"
    Then the advance has produced a "lender_advance" transaction of "1000.00" GBP
    And every transaction the advance produced points back to it
    And the advance is booked to "lender_clearing:acme_lender"

  Scenario: An advance under another lender's reference is refused
    The reference decides which lender's account the money is booked to, so an
    advance from "acme_lender" under another lender's reference would move money
    on that lender's account.

    When lender "acme_lender" advances "1000.00" GBP for order "order-1" under a reference from "other_lender"
    Then the advance is refused because "the advance is from acme_lender"
    And no advance is opened

  Scenario: A refund to the lender takes its tax off what is owed, and can't exceed the advance
    Given lender "acme_lender" advances "1000.00" GBP for order "order-1"
    When "600.00" GBP is refunded to the lender, including "100.00" GBP of "VAT"
    Then the advance has produced a "refund_to_lender" transaction of "600.00" GBP
    And the refund to the lender takes "100.00" GBP off the "VAT" owed
    # 400.00 is left, so one penny more is too much
    When another "400.01" GBP is refunded to the lender
    Then the refund is refused because "would give back more than the GBP 1000.00 advanced"
    And the advance has produced 2 transactions

  Scenario: A clawback takes back part of the advance
    In a clawback the lender takes back money it advanced, for example because
    the customer stopped paying. The customer then owes that money to the
    business again.

    Given lender "acme_lender" advances "1000.00" GBP for order "order-1"
    When the lender claws back "400.00" GBP of the advance
    Then the clawback is recorded on the advance
    And the advance has produced an "advance_clawback" transaction of "400.00" GBP

  Scenario: A clawback of more than is left of the advance is refused
    Recourse is between you and the lender. However a clawback comes about, it
    can't take back more of the advance than is left.

    Given lender "acme_lender" advances "1000.00" GBP for order "order-1"
    And the lender claws back "400.00" GBP of the advance
    # 600.00 is left, so one penny more is too much
    When the lender claws back "600.01" GBP of the advance
    Then the clawback is refused because "would give back more than the GBP 1000.00 advanced"
    And the advance has produced 2 transactions

  Scenario: Clawbacks and refunds to the lender together can't exceed the advance
    Given lender "acme_lender" advances "1000.00" GBP for order "order-1"
    And the lender claws back "400.00" GBP of the advance
    When another "600.00" GBP is refunded to the lender
    Then the advance has produced a "refund_to_lender" transaction of "600.00" GBP
    When another "0.01" GBP is refunded to the lender
    Then the refund is refused because "GBP 1000.00 has gone back already"

  Scenario: Commission is recorded as the lender states it
    The lender pays the business commission for each advance. The lender works
    out the figure, and the core records it as given.

    Given lender "acme_lender" advances "1000.00" GBP for order "order-1"
    When the lender pays "315.00" GBP of commission
    Then the advance has produced a "commission" transaction of "315.00" GBP

  Scenario: The lender can't take back more commission than it paid
    Given lender "acme_lender" advances "1000.00" GBP for order "order-1"
    And the lender pays "100.00" GBP of commission
    When the lender takes back "70.00" GBP of that commission
    Then the advance has produced a "commission_clawback" transaction of "70.00" GBP
    # 30.00 is left, so one penny more is too much
    When the lender takes back "30.01" GBP of that commission
    Then the clawback is refused because "cannot exceed the GBP 100.00 of commission recorded"

  Scenario: A lender figure sent twice under one reference is recorded once
    The lender may send the same figure again, and a retry reaches the core with
    a new transaction id. The lender's reference is what shows it is the same.

    Given lender "acme_lender" advances "1000.00" GBP for order "order-1"
    And the lender claws back "400.00" GBP under reference "CLW-1"
    When the lender sends a clawback of "400.00" GBP under reference "CLW-1" again
    Then the advance has produced 2 transactions

  Scenario: A reference used again for a different amount is refused
    Given lender "acme_lender" advances "1000.00" GBP for order "order-1"
    And the lender claws back "400.00" GBP under reference "CLW-1"
    When the lender sends a clawback of "450.00" GBP under reference "CLW-1" again
    Then the clawback is refused because "CLW-1 was already recorded as GBP 400.00"
    And the advance has produced 2 transactions

  Scenario: A reference used again for a different kind of payment is refused
    Given lender "acme_lender" advances "1000.00" GBP for order "order-1"
    And the lender claws back "400.00" GBP under reference "CLW-1"
    When the lender is refunded "400.00" GBP under reference "CLW-1"
    Then the refund is refused because "CLW-1 was already recorded as a clawback"
    And the advance has produced 2 transactions

  Scenario: Ending an agreement early splits the lender's figure into the cancelled sale and what is owed again
    The lender takes back one figure. The part that undoes the sale goes back to
    the lender as a refund, and its tax comes off what is owed. The rest is
    clawed back, and the customer owes it again.

    Given lender "acme_lender" advances "1000.00" GBP for order "order-1"
    When the lender ends the agreement early and takes back "500.00" GBP under reference "END-1" because it was "cancelled":
      | part            | amount | VAT   |
      | undoes the sale | 300.00 | 50.00 |
      | owed again      | 200.00 |       |
    Then the advance has produced a "refund_to_lender" transaction of "300.00" GBP
    And the refund to the lender takes "50.00" GBP off the "VAT" owed
    And the advance has produced an "advance_clawback" transaction of "200.00" GBP

  Scenario: An early ending whose parts don't add up to the lender's figure is refused
    Given lender "acme_lender" advances "1000.00" GBP for order "order-1"
    When the lender ends the agreement early and takes back "500.00" GBP: "300.00" GBP to undo the sale and "150.00" GBP owed again
    Then the early ending is refused because "the parts add up to GBP 450.00, not the lender's GBP 500.00"
    And the advance has produced 1 transaction

  Scenario: Paying the lender what the business owes clears the lender's balance
    Given lender "acme_lender" advances "1000.00" GBP for order "order-1"
    And lender "acme_lender" settles "1000.00" GBP into the bank under statement "STMT-2026-10"
    And "600.00" GBP is refunded to the lender
    Then the business owes lender "acme_lender" "600.00" GBP
    When the business pays lender "acme_lender" "600.00" GBP under statement "STMT-2026-11"
    Then the ledger has a "lender_payment" transaction of "600.00" GBP
    And it posts "Dr lender_clearing:acme_lender / Cr bank:main"
    And the business owes lender "acme_lender" "0.00" GBP

  Scenario Outline: A lender statement is booked according to which way its net went
    When lender "acme_lender"'s statement "STMT-2026-11" nets to "<net>" GBP
    Then <outcome>

    Examples:
      | net     | outcome                                                                    |
      | 855.00  | the ledger has a "lender_settlement" transaction of "855.00" GBP           |
      | -150.00 | the ledger has a "lender_payment" transaction of "150.00" GBP              |
      | 0.00    | no transaction is recorded and the statement is flagged as netting to zero |
