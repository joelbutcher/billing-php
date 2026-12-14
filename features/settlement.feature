Feature: Settlement reconciliation
  When a payment provider pays the merchant, it sends a report of what the
  payout covers: each charge and refund, and the fee taken on each. The merchant
  checks every line against its own books and records the fees and the payout.
  Anything that doesn't agree is flagged as a discrepancy for someone to look
  into. This is how a business that moves money keeps its books in line with
  its bank.

  Scenario: A clean report is matched, and its fee and payout are recorded
    Given "stripe" sends a report for payout "po_1"
    And it includes a "100.00" GBP charge "ch_1", less a "3.00" GBP fee
    When the merchant reconciles the report
    Then charge "ch_1" is matched to the books
    And a "fee" transaction of "3.00" GBP is recorded
    And a "payout" transaction of "97.00" GBP is recorded
    And no discrepancy is flagged

  Scenario: A charge the books have no record of is flagged
    Given "stripe" sends a report for payout "po_2"
    And it includes a "50.00" GBP charge "ch_unknown", less a "0.00" GBP fee
    And the books have no record of charge "ch_unknown"
    When the merchant reconciles the report
    Then charge "ch_unknown" is flagged as unknown to the books

  Scenario: A charge paid out for less than the books recorded is flagged
    Even a penny short is flagged.

    Given "stripe" sends a report for payout "po_4"
    And it includes a "99.99" GBP charge "ch_1", less a "3.00" GBP fee, which the books recorded as "100.00" GBP
    When the merchant reconciles the report
    Then charge "ch_1" is matched to the books
    And a "fee" transaction of "3.00" GBP is recorded
    And charge "ch_1" is flagged because its amount differs from the books

  Scenario: When refunds outweigh sales, the provider takes money back instead of paying out
    Given "stripe" sends a report for payout "po_5"
    And it includes a "100.00" GBP charge "ch_1", less a "3.00" GBP fee
    And it includes a "150.00" GBP refund "re_1", with "4.50" GBP of fees handed back
    When the merchant reconciles the report
    Then the provider takes "48.50" GBP back from the merchant instead of paying out
    And no discrepancy is flagged

  Scenario: A fee the provider hands back with a refund is recorded as a fee reversal
    A refund may hand back the fee the original charge cost. That is money
    coming back to the merchant, so it is recorded as a "fee_reversal". Recorded
    as a "fee" of the same amount, it would count as one more fee taken.

    Given "stripe" sends a report for payout "po_7"
    And it includes a "100.00" GBP charge "ch_1", less a "3.00" GBP fee
    And it includes a "50.00" GBP refund "re_1", with "1.50" GBP of fees handed back
    When the merchant reconciles the report
    Then a "fee" transaction of "3.00" GBP is recorded
    And a "fee_reversal" transaction of "1.50" GBP is recorded
    And no "fee" transaction of "1.50" GBP is recorded
    And a "payout" transaction of "48.50" GBP is recorded
    And no discrepancy is flagged
    And posting the period clears "gateway_clearing:stripe"
    And posting the period books "1.50" GBP of fees to "gateway_fees:stripe"

  Scenario: A negative payout is recorded as money taken back out of the bank
    If refunds outweigh sales, the provider takes money from the merchant's
    bank instead of paying into it. That is recorded as a "payout_reversal",
    which takes the money out of the bank account the payout would have gone
    into, so the books match the bank statement.

    Given "stripe" sends a report for payout "po_8"
    And it includes a "100.00" GBP charge "ch_1", less a "3.00" GBP fee
    And it includes a "150.00" GBP refund "re_1", with the provider keeping its fee
    When the merchant reconciles the report
    Then the provider takes "53.00" GBP back from the merchant instead of paying out
    And a "payout_reversal" transaction of "53.00" GBP is recorded
    And no "payout" transaction of "53.00" GBP is recorded
    And no discrepancy is flagged
    And posting the period clears "gateway_clearing:stripe"
    And posting the period takes "53.00" GBP out of "bank:default"

  Scenario: A charge the books are still waiting on, and no report has paid out, is flagged
    Given "stripe" sends a report for payout "po_6"
    And it includes a "100.00" GBP charge "ch_1", less a "3.00" GBP fee
    And the books are still waiting on a "75.00" GBP charge "ch_old" to be paid out
    When the merchant reconciles the report
    Then charge "ch_1" is matched to the books
    And charge "ch_old" is flagged as never paid out

  Scenario: A report whose payout doesn't match its lines is flagged
    Given "stripe" sends a report for payout "po_3"
    And it includes a "100.00" GBP charge "ch_1", less a "3.00" GBP fee, but says the payout is "90.00" GBP
    When the merchant reconciles the report
    Then payout "po_3" is flagged because its lines don't add up to it
