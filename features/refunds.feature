Feature: Refunds
  A refund gives a customer back money they paid. It is asked for, sent to the
  payment provider, and then either succeeds or fails. Every refund points back
  to the payment and the charge it gives money back from. Only a refund that
  succeeds is recorded as money going out.

  A refund can also go onto the customer's stored balance instead: credit the
  customer can spend later, rather than money sent back to their card. No
  provider is involved, so it succeeds as soon as it is accepted. In the books
  it becomes money owed to the customer rather than money paid out through the
  provider. Both kinds of refund count towards the same limit, so together they
  can never give back more than was charged.

  A refund can name the order line it is for, so returning one item from a
  basket of several says which item came back. One refund is one amount, so
  returning two items takes two refunds.

  Nothing here puts a time limit on refunds. Card schemes stop taking refunds
  after a while, and only the provider knows its own limit. A refund that is too
  late comes back as a failure with the provider's own code, and the money can
  go onto the customer's stored balance instead.

  Scenario: A full refund succeeds and is posted to the books
    Given payment "pay-1" captured "50.00" GBP through "stripe"
    When a refund of "50.00" GBP is requested and the gateway confirms it
    Then the refund has "succeeded"
    And the refund produces a "refund" of "50.00" GBP, traced back to the original charge
    And posting the refund debits "50.00" GBP to "refunds" and credits it to "gateway_clearing:stripe"

  Scenario: A partial refund gives back only part of the charge
    Given payment "pay-1" captured "100.00" GBP through "stripe"
    When a refund of "30.00" GBP is requested and the gateway confirms it
    Then the refund has "succeeded"
    And the refund produces a "refund" of "30.00" GBP, traced back to the original charge

  Scenario: A failed refund gives no money back
    Given payment "pay-1" captured "50.00" GBP through "stripe"
    When a refund of "50.00" GBP is requested and the gateway rejects it with code "refund_rejected"
    Then the refund has "failed"
    And no money is recorded as refunded

  Scenario: The provider can report a refund's success later
    Most providers tell you how a refund went some time after you ask, in a
    notification. The code that handles the notification passes it on as an
    instruction naming the refund.

    Given payment "pay-1" captured "50.00" GBP through "stripe"
    When a refund of "50.00" GBP is requested and the provider later reports it was sent and succeeded
    Then the refund has "succeeded"
    And the refund produces a "refund" of "50.00" GBP, traced back to the original charge

  Scenario: The provider can report a refund's failure later
    Given payment "pay-1" captured "50.00" GBP through "stripe"
    When a refund of "50.00" GBP is requested and the provider later reports it was sent and then failed with code "refund_rejected"
    Then the refund has "failed"
    And no money is recorded as refunded

  Scenario: Refunds together can't give back more than was charged
    Given payment "pay-1" captured "100.00" GBP through "stripe", of which "80.00" GBP has already been refunded
    When a refund of "30.00" GBP is requested
    Then the refund is refused because it is more than is left to refund

  Scenario: A refund onto the stored balance never goes to the provider
    Given payment "pay-1" captured "50.00" GBP through "stripe"
    When a refund of "20.00" GBP is requested onto the stored balance of customer "cus_1"
    Then the refund has "succeeded"
    And the refund produces a "refund to balance" of "20.00" GBP, traced back to the original charge
    And posting the refund debits "20.00" GBP to "refunds" and credits it to "customer_balance:internal"

  Scenario: Refunding onto the stored balance doesn't get round the limit
    Given payment "pay-1" captured "100.00" GBP through "stripe", of which "80.00" GBP has already been refunded
    When a refund of "30.00" GBP is requested onto the stored balance of customer "cus_1"
    Then the refund is refused because it is more than is left to refund

  Scenario: Returning one item says which order line the refund is for
    Given payment "pay-1" captured "100.00" GBP through "stripe"
    When a refund of "30.00" GBP for line "line-2" is requested and the gateway confirms it
    Then the refund has "succeeded"
    And the refund is for line "line-2"

  Scenario: A refund against the whole charge names no line
    Given payment "pay-1" captured "100.00" GBP through "stripe"
    When a refund of "30.00" GBP is requested and the gateway confirms it
    Then the refund is for no particular line

  Scenario: A refund the card scheme will no longer take goes onto the stored balance instead
    Given payment "pay-1" captured "50.00" GBP through "stripe"
    When a refund of "50.00" GBP is requested and the gateway rejects it with code "refund_window_expired"
    Then the refund has "failed"
    And no money is recorded as refunded
    When a refund of "50.00" GBP is requested onto the stored balance of customer "cus_1"
    Then the refund has "succeeded"
    And the refund produces a "refund to balance" of "50.00" GBP, traced back to the original charge
