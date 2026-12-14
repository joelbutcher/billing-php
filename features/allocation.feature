Feature: Allocation
  An order counts as paid because money has been allocated to it, not because a
  payment went through. Allocation is matching money to what an order owes. The
  money can come from a card payment, a lender's advance or a waiver, and one
  order can be paid from several of them.

  Allocation never puts more on an order than it owes. Anything extra is
  reported as overpaid, to the penny, and the business decides what to do with
  it. Each source can only take back the money it put in. Marking the order as
  paid is left to whoever listens for these records.

  Scenario: A payment for the full amount pays the order
    Given order "order-1" is for "50.00" GBP
    When payment "pay-1" puts "50.00" GBP towards it
    Then the order has been paid "50.00" GBP
    And the order still owes "0.00" GBP
    And the payment is recorded against the order

  Scenario: A part payment pays only what it covers
    Given order "order-1" is for "100.00" GBP
    When payment "pay-1" puts "40.00" GBP towards it
    Then the order has been paid "40.00" GBP
    And the order still owes "60.00" GBP

  Scenario: One payment can be split across two orders
    Given order "order-A" is for "30.00" GBP
    And order "order-B" is for "20.00" GBP
    When payment "pay-1" puts "30.00" GBP towards order "order-A"
    And payment "pay-1" puts "20.00" GBP towards order "order-B"
    Then order "order-A" has been paid "30.00" GBP
    And order "order-B" has been paid "20.00" GBP

  Scenario: A payment for too much fills the order and reports the extra
    Given order "order-1" is for "50.00" GBP
    When payment "pay-1" puts "60.00" GBP towards it
    Then the order has been paid "50.00" GBP
    And "10.00" GBP was overpaid

  Scenario: Two payments that together pay too much fill the order and report the extra
    Given order "order-1" is for "50.00" GBP
    When payment "pay-1" puts "30.00" GBP towards it
    And payment "pay-2" puts "30.00" GBP towards it
    Then the order has been paid "50.00" GBP
    And "10.00" GBP was overpaid

  Scenario: A payment can only take back money it put in
    Taking money back off an order is called a reversal. It happens when a
    payment is refunded or charged back.

    Given order "order-1" is for "50.00" GBP
    And payment "pay-1" has put "50.00" GBP towards it
    When payment "pay-2" tries to take back "50.00" GBP
    Then taking the money back is refused
    When payment "pay-1" takes back "50.00" GBP
    Then the order has been paid "0.00" GBP
    And the reversal is recorded against the order

  Scenario: A payment can be split across the order's lines
    Each line of an order owes its own share, and a payment can say how much
    goes to each line.

    Given order "order-1" is for "50.00" GBP: "30.00" GBP of "goods" and "20.00" GBP of "service"
    When payment "pay-1" puts "50.00" GBP towards it, split "30.00" GBP to "goods" and "20.00" GBP to "service"
    Then line "goods" has been paid "30.00" GBP
    And line "service" has been paid "20.00" GBP

  Scenario: A split that doesn't add up to the payment is refused
    Given order "order-1" is for "50.00" GBP: "30.00" GBP of "goods" and "20.00" GBP of "service"
    When payment "pay-1" puts "50.00" GBP towards it, split "30.00" GBP to "goods" and "10.00" GBP to "service"
    Then the split is refused

  Scenario: A deposit pays part of one line and a second payment pays the rest
    Given order "order-1" is for "50.00" GBP: "30.00" GBP of "goods" and "20.00" GBP of "service"
    When payment "pay-1" puts "20.00" GBP towards line "goods"
    Then line "goods" has been paid "20.00" GBP
    And the order still owes "30.00" GBP
    When payment "pay-2" puts "30.00" GBP towards it, split "10.00" GBP to "goods" and "20.00" GBP to "service"
    Then line "goods" has been paid "30.00" GBP
    And line "service" has been paid "20.00" GBP
    And the order still owes "0.00" GBP

  Scenario: Money past what a line still owes is reported as overpaid
    Given order "order-1" is for "50.00" GBP: "30.00" GBP of "goods" and "20.00" GBP of "service"
    When payment "pay-1" puts "20.00" GBP towards line "goods"
    And payment "pay-2" puts "20.00" GBP towards line "goods"
    Then line "goods" has been paid "30.00" GBP
    And "10.00" GBP was overpaid

  Scenario: Money for a line that is already paid is all reported as overpaid
    Given order "order-1" is for "50.00" GBP: "30.00" GBP of "goods" and "20.00" GBP of "service"
    When payment "pay-1" puts "30.00" GBP towards line "goods"
    And payment "pay-2" puts "5.00" GBP towards line "goods"
    Then line "goods" has been paid "30.00" GBP
    And "5.00" GBP was overpaid

  Scenario: A shortfall the business chooses not to collect is waived, not written off
    A waiver is the business deciding not to collect money it is owed. That is a
    choice, not a bad debt, so it is booked to waivers and not to bad_debt. It
    settles what the order owes, so the order counts as paid.

    Given order "order-1" is for "900.00" GBP
    And lender advance "adv-1" has put "900.00" GBP towards it
    And "200.00" GBP of lender advance "adv-1" has been given back
    When the business waives "200.00" GBP of what the order owes, under reference "WVR-1"
    Then the waiver is recorded as a "shortfall_waiver" transaction of "200.00" GBP
    And the waiver posts "Dr waivers / Cr accounts_receivable"
    And the order still owes "0.00" GBP

  Scenario: The business can't waive more than the order still owes
    Given order "order-1" is for "900.00" GBP
    And lender advance "adv-1" has put "700.00" GBP towards it
    # 200.00 is owed, so one penny more is too much
    When the business waives "200.01" GBP of what the order owes, under reference "WVR-1"
    Then the waiver is refused because "only GBP 200.00 is owed"
    And the order still owes "200.00" GBP

  Scenario: The same waiver arriving twice is recorded once
    Given order "order-1" is for "900.00" GBP
    And lender advance "adv-1" has put "700.00" GBP towards it
    And the business has waived "200.00" GBP of what the order owes, under reference "WVR-1"
    When the business waives "200.00" GBP of what the order owes, under reference "WVR-1"
    Then nothing new is recorded against the order
    And the order still owes "0.00" GBP
