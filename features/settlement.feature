Feature: Settlement reconciliation
  A payout/settlement report is ingested, its lines matched to known
  Transactions, fees and the payout recorded as Transactions, and any
  divergence from the ledger raised as a discrepancy — the control a
  money-moving business relies on to stay reconciled.

  Scenario: A clean payout report matches and records fee + payout
    Given a settlement report from provider "stripe" for payout "po_1"
    And it settles a "100.00" GBP charge "ch_1" with a "3.00" GBP fee
    When the report is ingested
    Then settlement line "ch_1" is matched
    And a "fee" transaction of "3.00" GBP is recorded
    And a "payout" transaction of "97.00" GBP is recorded
    And no settlement discrepancy is raised

  Scenario: An unmatched settlement line raises a discrepancy
    Given a settlement report from provider "stripe" for payout "po_2"
    And it settles a "50.00" GBP charge "ch_unknown" with a "0.00" GBP fee
    When the report is ingested with no matching transaction for "ch_unknown"
    Then a "billing.settlement.discrepancy_detected" fact is raised for line "ch_unknown"

  Scenario: A line settling less than the ledger recorded raises a discrepancy
    Given a settlement report from provider "stripe" for payout "po_4"
    And it settles a "99.99" GBP charge "ch_1" with a "3.00" GBP fee, which the ledger recorded as "100.00" GBP
    When the report is ingested
    Then settlement line "ch_1" is matched
    And a "fee" transaction of "3.00" GBP is recorded
    And a "billing.settlement.discrepancy_detected" fact is raised for the amount of line "ch_1"

  Scenario: A period whose refunds outweigh its sales settles to a negative payout
    Given a settlement report from provider "stripe" for payout "po_5"
    And it settles a "100.00" GBP charge "ch_1" with a "3.00" GBP fee
    And it refunds "150.00" GBP against "re_1", the gateway returning a "4.50" GBP fee
    When the report is ingested
    Then the settlement declares a payout of "-48.50" GBP
    And no settlement discrepancy is raised

  Scenario: A fee the gateway hands back with a refund is recorded running the other way
    A refund may return the processing fee the original charge cost. That is
    money coming back to the merchant, so it is recorded as a fee reversal of
    its magnitude: a "fee" of the same amount would book it as one more fee
    taken.

    Given a settlement report from provider "stripe" for payout "po_7"
    And it settles a "100.00" GBP charge "ch_1" with a "3.00" GBP fee
    And it refunds "50.00" GBP against "re_1", the gateway returning a "1.50" GBP fee
    When the report is ingested
    Then a "fee" transaction of "3.00" GBP is recorded
    And a "fee_reversal" transaction of "1.50" GBP is recorded
    And no "fee" transaction of "1.50" GBP is recorded
    And a "payout" transaction of "48.50" GBP is recorded
    And no settlement discrepancy is raised
    And posting the period nets "gateway_clearing:stripe" to "0.00" GBP
    And posting the period nets "gateway_fees:stripe" to "1.50" GBP

  Scenario: A negative payout is recorded as money pulled back out of the bank
    In a period whose refunds outweigh its sales, the gateway debits the
    merchant's bank instead of paying into it. That is recorded as a payout
    reversal of its magnitude, crediting the bank the payout would have landed
    in, so the books follow the bank statement.

    Given a settlement report from provider "stripe" for payout "po_8"
    And it settles a "100.00" GBP charge "ch_1" with a "3.00" GBP fee
    And it refunds "150.00" GBP against "re_1", the gateway keeping its fee
    When the report is ingested
    Then the settlement declares a payout of "-53.00" GBP
    And a "payout_reversal" transaction of "53.00" GBP is recorded
    And no "payout" transaction of "53.00" GBP is recorded
    And no settlement discrepancy is raised
    And posting the period nets "gateway_clearing:stripe" to "0.00" GBP
    And posting the period nets "bank:default" to "-53.00" GBP

  Scenario: A charge the ledger is still carrying and no report settles is raised
    Given a settlement report from provider "stripe" for payout "po_6"
    And it settles a "100.00" GBP charge "ch_1" with a "3.00" GBP fee
    And the ledger is still carrying an unsettled "75.00" GBP charge "ch_old"
    When the report is ingested
    Then settlement line "ch_1" is matched
    And a "billing.settlement.discrepancy_detected" fact is raised for unsettled charge "ch_old"

  Scenario: A report whose net disagrees with its lines raises a discrepancy
    Given a settlement report from provider "stripe" for payout "po_3"
    And it settles a "100.00" GBP charge "ch_1" with a "3.00" GBP fee but declares a payout of "90.00" GBP
    When the report is ingested
    Then a "billing.settlement.discrepancy_detected" fact is raised for payout "po_3"
