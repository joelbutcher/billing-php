Feature: Orders
  An order records what a customer has agreed to pay for. Its prices are fixed
  once it is placed. An order counts as paid because money has been allocated
  to it, meaning put towards it, not because a payment provider said yes.
  Only documents that correct or follow on from an earlier sale (a recurring
  invoice, an adjustment or a credit note) may include credit lines, which take
  money off the total.

  Scenario: A checkout order fixes its prices when it is placed
    Given a draft "checkout" order in GBP
    When I add a line "annual-plan" for "100.00" GBP
    And I apply a "10.00" GBP discount with the code "WELCOME10"
    And I place the order
    Then the amount due is "90.00" GBP
    And the order's status is "placed"
    And the order's history is "drafted, line added, discount applied, placed"

  Scenario: A placed order can't be changed
    Given a placed checkout order for "100.00" GBP
    When I try to add a line "extra" for "10.00" GBP
    Then the change is refused

  Scenario: An order can be cancelled
    Given a placed checkout order for "100.00" GBP
    When I cancel the order
    Then the order's status is "cancelled"

  Scenario: A recurring invoice takes a credit for unused time off its charge
    Given a draft "recurring-invoice" order in GBP
    When I add a line "upgrade-charge" for "30.00" GBP
    And I add a credit line "unused-time-credit" for "10.00" GBP
    And I place the order
    Then the order's status is "placed"
    And the amount due is "20.00" GBP

  Scenario Outline: An order for a new sale can't include a credit line
    Given a draft "<origin>" order in GBP
    When I add a line "item" for "30.00" GBP
    And I try to add a credit line "credit" for "10.00" GBP
    Then the change is refused

    Examples:
      | origin         |
      | checkout       |
      | manual         |
      | quote-accepted |

  Scenario Outline: A correcting document can include a credit line
    Given a draft "<origin>" order in GBP
    When I add a line "new-charge" for "30.00" GBP
    And I add a credit line "return-credit" for "10.00" GBP
    And I place the order
    Then the order's status is "placed"
    And the amount due is "20.00" GBP

    Examples:
      | origin            |
      | recurring-invoice |
      | adjustment        |
      | credit-note       |

  Scenario: A recurring invoice whose credits outweigh its charges gives the customer credit
    The customer owes nothing, and the 10.00 left over becomes credit they can
    spend later.

    Given a draft "recurring-invoice" order in GBP
    When I add a line "small-charge" for "30.00" GBP
    And I add a credit line "large-credit" for "40.00" GBP
    And I place the order
    Then the order's status is "placed"
    And the amount due is "0.00" GBP
    And the customer is given "10.00" GBP of credit
    And the order's history is "drafted, line added, line added, placed, netted to credit"

  Scenario: The VAT on a credit note moves onto the credit it gives the customer
    Given a draft "credit-note" order in GBP
    When I add a credit line "return" for "120.00" GBP including "20.00" GBP of "VAT_STD"
    And I place the order
    Then the order's status is "placed"
    And the amount due is "0.00" GBP
    And the customer is given "120.00" GBP of credit
    And that credit includes "20.00" GBP of "VAT_STD"
    And the order's history is "drafted, line added, placed, netted to credit"

  Scenario: Tax on a mixed document is netted code by code onto the credit
    The lines leave 20.00 to credit. Of the standard-rate VAT, 10.00 is taken
    off and 6.00 is charged, so the credit includes 4.00 of it.

    Given a draft "recurring-invoice" order in GBP
    When I add a line "new-plan" for "36.00" GBP including "6.00" GBP of "VAT_STD"
    And I add a credit line "old-plan-refund" for "60.00" GBP including "10.00" GBP of "VAT_STD"
    And I add a line "zero-rated-charge" for "4.00" GBP including "0.00" GBP of "VAT_ZERO"
    And I place the order
    Then the amount due is "0.00" GBP
    And the customer is given "20.00" GBP of credit
    And that credit includes "4.00" GBP of "VAT_STD"
    And that credit includes "0.00" GBP of "VAT_ZERO"

  Scenario: Tax larger than the credit stays on the placed order
    The credit to the customer is only 10.00, which is too small to carry the
    20.00 of VAT taken off. So the VAT is taken off when the order is placed,
    and the credit carries no tax.

    Given a draft "adjustment" order in GBP
    When I add a line "exempt-charge" for "110.00" GBP
    And I add a credit line "standard-rated-credit" for "120.00" GBP including "20.00" GBP of "VAT_STD"
    And I place the order
    Then the order's status is "placed"
    And the amount due is "0.00" GBP
    And the placed order takes "20.00" GBP off the "VAT_STD" owed
    And the customer is given "10.00" GBP of credit
    And that credit includes no tax
    And the order's history is "drafted, line added, line added, placed, netted to credit"

  Scenario: A checkout can't be placed when its discount is more than the basket
    Given a draft "checkout" order in GBP
    When I add a line "trinket" for "10.00" GBP
    And I apply a "20.00" GBP discount with the code "OVERSHOOT"
    And I try to place the order
    Then the change is refused

  Scenario: Allocated money decides whether an order is paid, and a chargeback can undo it
    A chargeback is when the customer's bank takes a payment back. Here it
    takes 40.00 back, leaving 60.00 allocated.

    Given a placed checkout order for "100.00" GBP
    When the order is now partly paid, with "40.00" GBP allocated to it
    Then the order's status is "partially_paid"
    When the order is now fully paid, with "100.00" GBP allocated to it
    Then the order's status is "paid"
    When the order is now partly paid, with "60.00" GBP allocated to it
    Then the order's status is "partially_paid"

  Scenario: A paid order can't be placed again
    Given a placed checkout order for "100.00" GBP
    When the order is now fully paid, with "100.00" GBP allocated to it
    And I try to place the order
    Then the change is refused
    And the order's status is "paid"

  Scenario: An order with all its money taken back is unpaid, not partly paid
    Given a placed checkout order for "100.00" GBP
    When the order is now fully paid, with "100.00" GBP allocated to it
    And nothing is allocated to the order any more
    Then the order's status is "placed"
    And the amount due is "100.00" GBP

  Scenario: Nothing allocated doesn't count as partly paid
    Given a placed checkout order for "100.00" GBP
    When I try to mark the order partly paid, with "0.00" GBP allocated to it
    Then the change is refused

  Scenario: A paid order is refunded in part, then in full
    Given a placed checkout order for "100.00" GBP
    When the order is now fully paid, with "100.00" GBP allocated to it
    And the order is now partly refunded, with "40.00" GBP refunded so far
    Then the order's status is "partially_refunded"
    When the order is now fully refunded, with "100.00" GBP refunded in all
    Then the order's status is "refunded"

  Scenario: A partly refunded order can take more partial refunds before the last one
    Each refund records the total refunded so far, which can only go up.

    Given a placed checkout order for "100.00" GBP
    When the order is now fully paid, with "100.00" GBP allocated to it
    And the order is now partly refunded, with "20.00" GBP refunded so far
    And the order is now partly refunded, with "50.00" GBP refunded so far
    Then the order's status is "partially_refunded"
    When I try to mark the order partly refunded, with "50.00" GBP refunded so far
    Then the change is refused
    When the order is now fully refunded, with "100.00" GBP refunded in all
    Then the order's status is "refunded"

  Scenario: A completed order can still be refunded
    Given a placed checkout order for "100.00" GBP
    When the order is now fully paid, with "100.00" GBP allocated to it
    And the order is marked complete
    And the order is now partly refunded, with "30.00" GBP refunded so far
    Then the order's status is "partially_refunded"
    When the order is now fully refunded, with "100.00" GBP refunded in all
    Then the order's status is "refunded"

  Scenario: A chargeback after a partial refund leaves the order partly paid
    The refund gave back 20.00 and a chargeback takes 30.00 of the 80.00 the
    order still held, so 50.00 is still allocated to it.

    Given a placed checkout order for "100.00" GBP
    When the order is now fully paid, with "100.00" GBP allocated to it
    And the order is now partly refunded, with "20.00" GBP refunded so far
    And the order is now partly paid, with "50.00" GBP allocated to it
    Then the order's status is "partially_paid"

  Scenario: A chargeback of everything a partly refunded order still holds leaves it unpaid
    Given a placed checkout order for "100.00" GBP
    When the order is now fully paid, with "100.00" GBP allocated to it
    And the order is now partly refunded, with "20.00" GBP refunded so far
    And nothing is allocated to the order any more
    Then the order's status is "placed"
    And the amount due is "100.00" GBP

  Scenario: Refunding part of a partly paid order takes back money allocated to it
    A refund moves cash. On an order that was never paid in full it takes back
    money allocated to the order, so the order stays partly paid or goes back
    to placed. What the customer owes stays the same until a credit note
    reduces it.

    Given a placed checkout order for "100.00" GBP
    When the order is now partly paid, with "40.00" GBP allocated to it
    And I try to mark the order partly refunded, with "10.00" GBP refunded so far
    Then the change is refused
    When the order is now partly paid, with "30.00" GBP allocated to it
    Then the order's status is "partially_paid"
    And the amount due is "100.00" GBP
    When nothing is allocated to the order any more
    Then the order's status is "placed"

  Scenario: A partly paid order can be given a new payment deadline and then expire
    Given a placed checkout order for "100.00" GBP
    When the order is now partly paid, with "20.00" GBP allocated to it
    And a new payment deadline is set on the order
    And the order expires
    Then the order's status is "expired"
    And the order's history is "drafted, line added, placed, marked partially paid, payment deadline set, expired"
