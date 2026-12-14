Feature: Lender statements
  A lender sends a statement: the net amount it is settling, and the lines that
  make up that net. The core checks each line against the advances,
  commissions, clawbacks and refunds it has already recorded.

  A line that agrees is matched. A line with no record behind it is flagged. A
  line whose amount differs from the record is flagged with both figures, and
  is not matched. If the lines don't add up to the net, that is flagged too.

  The net is booked whatever is flagged, because that money really moved. Any
  disagreement is flagged alongside it for someone to look into.

  Scenario: A statement whose lines all match books its net
    Given lender "acme_lender" advances "1000.00" GBP for order "order-1" under reference "ADV-1"
    And the lender claws back "400.00" GBP under reference "CLW-1"
    When lender "acme_lender"'s statement "STMT-2026-11" nets to "600.00" GBP with lines:
      | reference | amount   |
      | ADV-1     | 1000.00  |
      | CLW-1     | -400.00  |
    Then both lines are matched
    And the ledger has a "lender_settlement" transaction of "600.00" GBP
    And that transaction points back to the statement
    And the statement has no discrepancies

  Scenario: A line with no record behind it is flagged, and the net is still booked
    Given lender "acme_lender" advances "1000.00" GBP for order "order-1" under reference "ADV-1"
    When lender "acme_lender"'s statement "STMT-2026-11" nets to "990.00" GBP with lines:
      | reference | amount  |
      | ADV-1     | 1000.00 |
      | FEE-1     | -10.00  |
    Then the statement flags "FEE-1" as an unmatched line
    And nothing else is flagged
    And the ledger has a "lender_settlement" transaction of "990.00" GBP

  Scenario: A line whose amount differs from the record is flagged
    The lender ended the agreement early, taking back 800.00: 750.00 refunded
    to the lender and 50.00 clawed back. Both sit under one reference, so the
    books hold 800.00 against the statement's 750.00.

    Given lender "acme_lender" advances "1000.00" GBP for order "order-1" under reference "ADV-1"
    And the lender ends the agreement early under reference "END-1", taking back "800.00" GBP with "750.00" undone
    When lender "acme_lender"'s statement "STMT-2026-12" nets to "-750.00" GBP with lines:
      | reference | amount  |
      | END-1     | -750.00 |
    Then the statement flags "END-1" as an amount mismatch of "-750.00" GBP against "-800.00" GBP
    And no line is matched
    And nothing else is flagged
    And the ledger has a "lender_payment" transaction of "750.00" GBP

  Scenario: Lines that don't add up to the net are flagged
    Every line matches a record, so the only problem is the statement's own
    arithmetic.

    Given lender "acme_lender" advances "1000.00" GBP for order "order-1" under reference "ADV-1"
    And the lender claws back "500.00" GBP under reference "CLW-1"
    When lender "acme_lender"'s statement "STMT-2026-11" nets to "600.00" GBP with lines:
      | reference | amount  |
      | ADV-1     | 1000.00 |
      | CLW-1     | -500.00 |
    Then the statement flags a net mismatch of "600.00" GBP against "500.00" GBP
    And nothing else is flagged
    And the ledger has a "lender_settlement" transaction of "600.00" GBP

  Scenario: A statement that nets to zero records no transaction
    Given lender "acme_lender" advances "1000.00" GBP for order "order-1" under reference "ADV-1"
    And the lender claws back "1000.00" GBP under reference "CLW-1"
    When lender "acme_lender"'s statement "STMT-2026-11" nets to "0.00" GBP with lines:
      | reference | amount   |
      | ADV-1     | 1000.00  |
      | CLW-1     | -1000.00 |
    Then both lines are matched
    And the statement has no discrepancies
    And the statement nets to zero and records no transaction
