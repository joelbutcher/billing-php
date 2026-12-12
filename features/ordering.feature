Feature: Order commitment lifecycle
  An Order is the customer's intent or commitment to a financial exchange.
  Pricing freezes at placement; an order becomes paid because funding was
  allocated to it, not because a gateway said yes; signed lines are permitted
  only on corrective documents.

  Scenario: A checkout order freezes its pricing when placed
    Given a drafted "checkout" order in GBP
    When I add a line "annual-plan" of 1 x "100.00" GBP
    And I apply a "10.00" GBP fixed discount labelled "WELCOME10"
    And I place the order
    Then the amount due is "90.00" GBP
    And the order state is "placed"
    And the order stream records "billing.order.drafted, billing.order.line_added, billing.order.discount_applied, billing.order.placed"

  Scenario: A placed order cannot be amended
    Given a placed "checkout" order worth "100.00" GBP
    When I try to add a line "extra" of 1 x "10.00" GBP
    Then the change is rejected

  Scenario: An order can be cancelled
    Given a placed "checkout" order worth "100.00" GBP
    When I cancel the order
    Then the order state is "cancelled"

  Scenario: A recurring invoice nets a proration credit against its charge
    Given a drafted "recurring-invoice" order in GBP
    When I add a line "upgrade-charge" of 1 x "30.00" GBP
    And I add a line "unused-time-credit" of 1 x "-12.00" GBP
    And I place the order
    Then the order state is "placed"
    And the amount due is "18.00" GBP

  Scenario Outline: Every origin that starts a fresh sale rejects signed lines outright
    Given a drafted "<origin>" order in GBP
    When I add a line "item" of 1 x "30.00" GBP
    And I try to add a line "credit" of 1 x "-12.00" GBP
    Then the change is rejected

    Examples:
      | origin         |
      | checkout       |
      | manual         |
      | quote-accepted |

  Scenario Outline: Every corrective document may carry signed lines
    Given a drafted "<origin>" order in GBP
    When I add a line "new-charge" of 1 x "30.00" GBP
    And I add a line "return-credit" of 1 x "-12.00" GBP
    And I place the order
    Then the order state is "placed"
    And the amount due is "18.00" GBP

    Examples:
      | origin            |
      | recurring-invoice |
      | adjustment        |
      | credit-note       |

  Scenario: A recurring invoice that nets below zero places at zero and credits the excess
    Given a drafted "recurring-invoice" order in GBP
    When I add a line "small-charge" of 1 x "30.00" GBP
    And I add a line "large-credit" of 1 x "-42.00" GBP
    And I place the order
    Then the order state is "placed"
    And the amount due is "0.00" GBP
    And the order raises customer credit of "12.00" GBP
    And the order stream records "billing.order.drafted, billing.order.line_added, billing.order.line_added, billing.order.placed, billing.order.netted_to_credit"

  Scenario: A taxed credit note that nets below zero carries its tax on the credit
    Given a drafted "credit-note" order in GBP
    When I add a line "return" of "-120.00" GBP including "-20.00" GBP of "VAT_STD" tax
    And I place the order
    Then the order state is "placed"
    And the amount due is "0.00" GBP
    And the order raises customer credit of "120.00" GBP
    And the customer credit carries "20.00" GBP of "VAT_STD" tax
    And the order stream records "billing.order.drafted, billing.order.line_added, billing.order.placed, billing.order.netted_to_credit"

  Scenario: A mixed document's tax nets within each code onto the credit
    Given a drafted "recurring-invoice" order in GBP
    When I add a line "new-plan" of "36.00" GBP including "6.00" GBP of "VAT_STD" tax
    And I add a line "old-plan-refund" of "-60.00" GBP including "-10.00" GBP of "VAT_STD" tax
    And I add a line "zero-rated-charge" of "4.00" GBP including "0.00" GBP of "VAT_ZERO" tax
    And I place the order
    Then the amount due is "0.00" GBP
    And the order raises customer credit of "20.00" GBP
    And the customer credit carries "4.00" GBP of "VAT_STD" tax
    And the customer credit carries "0.00" GBP of "VAT_ZERO" tax

  Scenario: A credit that would relieve more tax than it is worth leaves the relief on the placement
    Given a drafted "adjustment" order in GBP
    When I add a line "exempt-charge" of 1 x "110.00" GBP
    And I add a line "standard-rated-credit" of "-120.00" GBP including "-20.00" GBP of "VAT_STD" tax
    And I place the order
    Then the order state is "placed"
    And the amount due is "0.00" GBP
    And the placement carries "-20.00" GBP of "VAT_STD" tax
    And the order raises customer credit of "10.00" GBP
    And the customer credit carries no tax
    And the order stream records "billing.order.drafted, billing.order.line_added, billing.order.line_added, billing.order.placed, billing.order.netted_to_credit"

  Scenario: A checkout whose discount exceeds its basket is refused at placement
    Given a drafted "checkout" order in GBP
    When I add a line "trinket" of 1 x "5.00" GBP
    And I apply a "20.00" GBP fixed discount labelled "OVERSHOOT"
    And I try to place the order
    Then the change is rejected

  Scenario: Allocation facts drive paid state, and a partial chargeback reverses it
    Given a placed "checkout" order worth "100.00" GBP
    When the order is marked partially paid with "40.00" GBP
    Then the order state is "partially_paid"
    When the order is marked paid with "100.00" GBP
    Then the order state is "paid"
    When the order is marked partially paid with "60.00" GBP
    Then the order state is "partially_paid"

  Scenario: A paid order cannot be placed again
    Given a placed "checkout" order worth "100.00" GBP
    When the order is marked paid with "100.00" GBP
    And I try to place the order
    Then the change is rejected
    And the order state is "paid"

  Scenario: A fully reversed order is unpaid, not partially paid
    Given a placed "checkout" order worth "100.00" GBP
    When the order is marked paid with "100.00" GBP
    And the order is marked unpaid
    Then the order state is "placed"
    And the amount due is "100.00" GBP

  Scenario: Nothing allocated is not a partial allocation
    Given a placed "checkout" order worth "100.00" GBP
    When I try to mark the order partially paid with "0.00" GBP
    Then the change is rejected

  Scenario: A paid order refunds partially, then in full
    Given a placed "checkout" order worth "100.00" GBP
    When the order is marked paid with "100.00" GBP
    And the order is marked partially refunded with "40.00" GBP
    Then the order state is "partially_refunded"
    When the order is marked refunded with "100.00" GBP
    Then the order state is "refunded"

  Scenario: A partially refunded order takes further partial refunds before the last one
    Each refund marks the running total refunded so far, which only grows.

    Given a placed "checkout" order worth "100.00" GBP
    When the order is marked paid with "100.00" GBP
    And the order is marked partially refunded with "20.00" GBP
    And the order is marked partially refunded with "50.00" GBP
    Then the order state is "partially_refunded"
    When I try to mark the order partially refunded with "50.00" GBP
    Then the change is rejected
    When the order is marked refunded with "100.00" GBP
    Then the order state is "refunded"

  Scenario: A completed order can still be refunded
    Given a placed "checkout" order worth "100.00" GBP
    When the order is marked paid with "100.00" GBP
    And the order is marked complete
    And the order is marked partially refunded with "30.00" GBP
    Then the order state is "partially_refunded"
    When the order is marked refunded with "100.00" GBP
    Then the order state is "refunded"

  Scenario: A chargeback after a partial refund leaves the order partially paid
    The refund gave back 20.00 and a chargeback takes 30.00 of the 80.00 the
    order still held, so 50.00 is still allocated against it.

    Given a placed "checkout" order worth "100.00" GBP
    When the order is marked paid with "100.00" GBP
    And the order is marked partially refunded with "20.00" GBP
    And the order is marked partially paid with "50.00" GBP
    Then the order state is "partially_paid"

  Scenario: A chargeback of everything a partially refunded order still holds leaves it unpaid
    Given a placed "checkout" order worth "100.00" GBP
    When the order is marked paid with "100.00" GBP
    And the order is marked partially refunded with "20.00" GBP
    And the order is marked unpaid
    Then the order state is "placed"
    And the amount due is "100.00" GBP

  Scenario: Refunding part of a partially paid order takes its funding back
    A refund is a cash movement. On an order that was never paid in full it
    takes funding back: the order stays partially paid, or falls back to
    placed, and what it owes stands until a credit note reduces it.

    Given a placed "checkout" order worth "100.00" GBP
    When the order is marked partially paid with "40.00" GBP
    And I try to mark the order partially refunded with "10.00" GBP
    Then the change is rejected
    When the order is marked partially paid with "30.00" GBP
    Then the order state is "partially_paid"
    And the amount due is "100.00" GBP
    When the order is marked unpaid
    Then the order state is "placed"

  Scenario: A partially paid order accepts a reset deadline and can expire
    Given a placed "checkout" order worth "100.00" GBP
    When the order is marked partially paid with "20.00" GBP
    And a payment deadline is reset on the order
    And the order expires
    Then the order state is "expired"
    And the order stream records "billing.order.drafted, billing.order.line_added, billing.order.placed, billing.order.marked_partially_paid, billing.order.payment_deadline_set, billing.order.expired"
