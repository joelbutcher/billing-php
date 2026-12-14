Feature: Lender statements
  A lender sends a statement: the net it settles and the lines that make that net up. The
  core takes it in line by line against the advances, commissions, clawbacks and refunds it
  already recorded. A line that matches is matched, a line nothing records is flagged, a
  line that moves a different figure from the recorded fact is flagged with both figures
  and is not matched,
  and a net its own lines do not add up to is flagged too. The net is booked whatever is
  flagged, because that money really moved, and the disagreement is raised beside it.

  Scenario: A statement whose lines match the recorded facts books its net
    Given lender "acme_lender" advances "900.00" GBP for order "order-1" under reference "ADV-1"
    And the lender's clawback of "400.00" GBP under reference "CLW-1" is recorded
    When lender "acme_lender"'s statement "STMT-2026-11" nets to "500.00" GBP with lines:
      | reference | amount  |
      | ADV-1     | 900.00  |
      | CLW-1     | -400.00 |
    Then both lines are matched
    And the ledger has a "lender_settlement" transaction of "500.00" GBP
    And that transaction's provenance is the statement
    And the statement has no discrepancies

  Scenario: A line nothing records is flagged and the net is still booked
    Given lender "acme_lender" advances "900.00" GBP for order "order-1" under reference "ADV-1"
    When lender "acme_lender"'s statement "STMT-2026-11" nets to "890.00" GBP with lines:
      | reference | amount |
      | ADV-1     | 900.00 |
      | FEE-1     | -10.00 |
    Then the statement flags "FEE-1" as an unmatched line
    And nothing else is flagged
    And the ledger has a "lender_settlement" transaction of "890.00" GBP

  Scenario: A line that moves a different figure from the recorded fact is flagged
    The lender's early ending is two facts under one reference, 799.50 refunded to the
    lender and 0.50 clawed back, so the ledger holds 800.00 against the line's 799.50.

    Given lender "acme_lender" advances "900.00" GBP for order "order-1" under reference "ADV-1"
    And the lender ends the agreement early under reference "END-1", taking back "800.00" GBP with "799.50" undone
    When lender "acme_lender"'s statement "STMT-2026-12" nets to "-799.50" GBP with lines:
      | reference | amount  |
      | END-1     | -799.50 |
    Then the statement flags "END-1" as an amount mismatch of "-799.50" GBP against "-800.00" GBP
    And no line is matched
    And nothing else is flagged
    And the ledger has a "lender_payment" transaction of "799.50" GBP

  Scenario: Lines that do not add up to the net are flagged
    Every line matches a recorded fact, so the only disagreement is the statement's own arithmetic.

    Given lender "acme_lender" advances "900.00" GBP for order "order-1" under reference "ADV-1"
    And the lender's clawback of "450.00" GBP under reference "CLW-1" is recorded
    When lender "acme_lender"'s statement "STMT-2026-11" nets to "500.00" GBP with lines:
      | reference | amount  |
      | ADV-1     | 900.00  |
      | CLW-1     | -450.00 |
    Then the statement flags a net mismatch of "500.00" GBP against "450.00" GBP
    And nothing else is flagged
    And the ledger has a "lender_settlement" transaction of "500.00" GBP

  Scenario: A statement that nets to zero with matched lines records no transaction
    Given lender "acme_lender" advances "900.00" GBP for order "order-1" under reference "ADV-1"
    And the lender's clawback of "900.00" GBP under reference "CLW-1" is recorded
    When lender "acme_lender"'s statement "STMT-2026-11" nets to "0.00" GBP with lines:
      | reference | amount  |
      | ADV-1     | 900.00  |
      | CLW-1     | -900.00 |
    Then both lines are matched
    And the statement has no discrepancies
    And the statement nets to zero and records no transaction
