Feature: Allocation matching engine
  Allocation is the per-obligation matching engine, and an order becomes paid
  because funding was allocated to it. Each aggregate owns an order's
  obligation cap, records funding applied from one or more sources, detects
  overpayment as an exact excess, and reverses per funding source. It emits
  facts only: marking the order paid and disposing of any excess are left to
  whatever consumes those facts.

  Scenario: A captured payment fully allocates to one obligation
    Given an obligation of "42.00" GBP for order "order-1"
    When a captured payment "pay-1" allocates "42.00" GBP
    Then the total allocated is "42.00" GBP
    And the remaining is "0.00" GBP
    And an "billing.allocation.recorded" fact is emitted

  Scenario: A partial payment allocates only what it funds
    Given an obligation of "100.00" GBP for order "order-1"
    When a captured payment "pay-1" allocates "40.00" GBP
    Then the total allocated is "40.00" GBP
    And the remaining is "60.00" GBP

  Scenario: One payment splits across two independent obligations
    Given an obligation of "30.00" GBP for order "order-A"
    And a second obligation of "20.00" GBP for order "order-B"
    When captured payment "pay-1" allocates "30.00" GBP to the first
    And captured payment "pay-1" allocates "20.00" GBP to the second
    Then the total allocated is "30.00" GBP on the first
    And the total allocated is "20.00" GBP on the second

  Scenario: Overpayment caps at the obligation and detects the exact excess
    Given an obligation of "42.00" GBP for order "order-1"
    When a captured payment "pay-1" allocates "50.00" GBP
    Then the total allocated is "42.00" GBP
    And an "billing.allocation.overpayment_detected" fact for "8.00" GBP is emitted

  Scenario: Repeated stale offers cannot exceed the owned obligation
    Given an obligation of "42.00" GBP for order "order-1"
    When a captured payment "pay-1" allocates "30.00" GBP
    And a captured payment "pay-2" allocates "30.00" GBP
    Then the total allocated is "42.00" GBP
    And the cumulative overpayment excess is "18.00" GBP

  Scenario: A funding source reverses only its own net
    Given an obligation of "42.00" GBP for order "order-1"
    And a captured payment "pay-1" has allocated "42.00" GBP
    When captured payment "pay-2" attempts to reverse "42.00" GBP
    Then the reversal is rejected
    When captured payment "pay-1" reverses "42.00" GBP
    Then the total allocated is "0.00" GBP
    And an "billing.allocation.reversed" fact is emitted

  Scenario: Line-level allocation splits value across the order's lines
    Given an obligation of "50.00" GBP for order "order-1" with line caps "goods" "30.00" GBP and "service" "20.00" GBP
    When captured payment "pay-1" allocates "50.00" GBP line-level "goods" "30.00" GBP and "service" "20.00" GBP
    Then the allocation to line "goods" is "30.00" GBP
    And the allocation to line "service" is "20.00" GBP

  Scenario: A line split that does not exhaust what the source offered is rejected
    Given an obligation of "50.00" GBP for order "order-1" with line caps "goods" "30.00" GBP and "service" "20.00" GBP
    When captured payment "pay-1" allocates "50.00" GBP line-level "goods" "30.00" GBP and "service" "10.00" GBP
    Then the line allocation is rejected

  Scenario: A deposit part-funds a line-itemised order and another source funds the balance
    Given an obligation of "50.00" GBP for order "order-1" with line caps "goods" "30.00" GBP and "service" "20.00" GBP
    When captured payment "pay-1" allocates "20.00" GBP line-level to "goods"
    Then the allocation to line "goods" is "20.00" GBP
    And the remaining is "30.00" GBP
    When captured payment "pay-2" allocates "30.00" GBP line-level "goods" "10.00" GBP and "service" "20.00" GBP
    Then the allocation to line "goods" is "30.00" GBP
    And the allocation to line "service" is "20.00" GBP
    And the remaining is "0.00" GBP

  Scenario: A second source past a line's remaining cap is capped and the excess spills
    Given an obligation of "50.00" GBP for order "order-1" with line caps "goods" "30.00" GBP and "service" "20.00" GBP
    When captured payment "pay-1" allocates "20.00" GBP line-level to "goods"
    And captured payment "pay-2" allocates "20.00" GBP line-level to "goods"
    Then the allocation to line "goods" is "30.00" GBP
    And an "billing.allocation.overpayment_detected" fact for "10.00" GBP is emitted

  Scenario: An offer against a fully-funded line spills entirely as overpayment
    Given an obligation of "50.00" GBP for order "order-1" with line caps "goods" "30.00" GBP and "service" "20.00" GBP
    When captured payment "pay-1" allocates "30.00" GBP line-level to "goods"
    And captured payment "pay-2" allocates "5.00" GBP line-level to "goods"
    Then the allocation to line "goods" is "30.00" GBP
    And an "billing.allocation.overpayment_detected" fact for "5.00" GBP is emitted

  Scenario: A shortfall the business chooses not to collect is waived, not written off
    A waiver is a decision, so it posts to waivers and not to bad_debt. It closes
    what the order owes, so the order reads as paid.

    Given an obligation of "900.00" GBP for order "order-1"
    And a lender advance "adv-1" has allocated "900.00" GBP
    And lender advance "adv-1" has given back "200.00" GBP
    When the business waives "200.00" GBP on the order under reference "WVR-1"
    Then the waiver is a "shortfall_waiver" transaction of "200.00" GBP
    And the waiver posts "Dr waivers / Cr accounts_receivable"
    And the remaining is "0.00" GBP

  Scenario: A waiver larger than what the order still owes is refused
    Given an obligation of "900.00" GBP for order "order-1"
    And a lender advance "adv-1" has allocated "700.00" GBP
    When the business waives "200.01" GBP on the order under reference "WVR-1"
    Then the waiver is refused because "only GBP 200.00 is owed"
    And the remaining is "200.00" GBP

  Scenario: The same waiver delivered twice is recorded once
    Given an obligation of "900.00" GBP for order "order-1"
    And a lender advance "adv-1" has allocated "700.00" GBP
    And the business has waived "200.00" GBP on the order under reference "WVR-1"
    When the business waives "200.00" GBP on the order under reference "WVR-1"
    Then no allocation fact is emitted
    And the remaining is "0.00" GBP
