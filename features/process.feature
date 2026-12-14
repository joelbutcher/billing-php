Feature: Following an order from payment to settlement
  Paying for an order involves several parts of the system: the order itself, the payment
  provider, the lender, the customer's credit and the allocation that records which money
  went to which order. An order counts as paid because money has been allocated to it, in
  other words put towards it, not just because a payment succeeded.

  Each order has a settlement process that follows it until it is paid and closed. It sets a
  payment deadline, puts each payment towards the order and asks the customer for another way
  to pay when a payment fails. Other processes follow a lender's advance, a card
  authorisation, a direct debit, a chargeback, a refund and the payout reports. Messages can
  arrive late, out of order or more than once, and each process copes with all three. When
  money goes back out, nothing is undone. A reversal is recorded instead.

  Scenario: A lender's advance pays for the order like any other payment
    Given an order for "900.00" GBP is awaiting payment
    When the lender advances "900.00" GBP for the order
    Then the advance is put towards the order as money from the lender
    And the order has "0.00" GBP unpaid
    And the order is marked as "paid"

  Scenario: Handling an advance finishes only once its allocation is confirmed
    Given an order for "900.00" GBP is awaiting payment
    When the lender advances "900.00" GBP for the order
    Then the advance is still waiting for its allocation to be confirmed
    And the order's settlement is waiting for the allocation
    When the advance's allocation is confirmed
    Then handling of the advance is finished

  Scenario: Once the order is paid, its settlement stops chasing payment
    Given an order for "900.00" GBP is awaiting payment
    And the lender advances "900.00" GBP for the order
    When the advance's allocation is confirmed and the order is marked paid
    Then the order's settlement is still watching for payments
    When the order is completed
    Then the order's settlement is closed

  Scenario: A deposit and a lender's advance pay for one order between them
    Given an order for "900.00" GBP is awaiting payment
    And a deposit of "100.00" GBP has already been put towards the order
    When the lender advances "800.00" GBP for the order
    Then the order has "0.00" GBP unpaid
    And the order is marked as "paid"

  Scenario: One advance for two orders is split between them, not counted twice
    Given an order for "500.00" GBP is awaiting payment
    And a second order for "300.00" GBP is awaiting payment
    When the lender advances "800.00" GBP for both orders
    Then the order has "0.00" GBP unpaid
    And the second order has "0.00" GBP unpaid

  Scenario: The lender's funding message arriving twice does not pay the order twice
    Given an order for "900.00" GBP is awaiting payment
    When the lender advances "900.00" GBP for the order
    And the lender's funding message arrives again
    Then nothing more happens
    And the order has "0.00" GBP unpaid

  Scenario: A clawback takes the advance back off the order, as a chargeback does
    A clawback is the lender taking back money it advanced.

    Given an order for "900.00" GBP is awaiting payment
    And the lender advances "900.00" GBP for the order
    When the lender claws the advance back
    Then the advance is taken off the order
    And the order has "900.00" GBP unpaid

  Scenario: The business hears of a clawback only once its reversal is confirmed
    Given an order for "900.00" GBP is awaiting payment
    And the lender advances "900.00" GBP for the order
    When the lender claws the advance back
    Then the business has not been told yet
    When the reversal is confirmed
    Then the business is told the advance was taken back from the order

  Scenario: A partial clawback leaves the rest of the advance on the order
    Given an order for "900.00" GBP is awaiting payment
    And the lender advances "900.00" GBP for the order
    When the lender claws back "400.00" GBP
    Then the order has "400.00" GBP unpaid

  Scenario: A clawback message arriving twice does not take the advance back twice
    Given an order for "900.00" GBP is awaiting payment
    And the lender advances "900.00" GBP for the order
    When the lender claws the advance back
    And the clawback message arrives again
    Then nothing more happens
    And the order has "900.00" GBP unpaid

  Scenario: The customer's own credit pays for the order before any card is charged
    Given the customer has "900.00" GBP of credit on their account
    And an order for "900.00" GBP is awaiting payment
    Then "900.00" GBP of the customer's credit is put towards the order
    And the order has "0.00" GBP unpaid
    And the order shows as "paid"
    And the customer has "0.00" GBP of credit left

  Scenario: When credit covers part of the order, the card is charged only for the rest
    Given the customer has "300.00" GBP of credit on their account
    And an order for "900.00" GBP is awaiting payment
    Then "300.00" GBP of the customer's credit is put towards the order
    And the order has "600.00" GBP unpaid
    And the order shows as "partially_paid"
    When the customer makes a one-off card payment of "600.00" GBP
    Then the order is paid with "300.00" GBP of credit and "600.00" GBP by card
    And the order shows as "paid"

  Scenario: No more credit is used than the order is for
    Given the customer has "2000.00" GBP of credit on their account
    And an order for "900.00" GBP is awaiting payment
    Then "900.00" GBP of the customer's credit is put towards the order
    And the customer has "1100.00" GBP of credit left

  Scenario: A customer with no credit pays by card alone
    Given an order for "900.00" GBP is awaiting payment
    Then none of the customer's credit is used
    When the customer makes a one-off card payment of "900.00" GBP
    Then the order has "0.00" GBP unpaid
    And the order shows as "paid"

  Scenario: A card payment that arrives before its order still pays for it once the order is placed
    A one-off card payment has no authorisation or direct debit to follow it, so the order's
    settlement holds the money until the order exists to put it towards.

    Given the customer made a one-off card payment of "900.00" GBP before the order existed
    When an order for "900.00" GBP is placed
    Then the order has "0.00" GBP unpaid
    And the order shows as "paid"

  Scenario: Credit is still used for what an early card payment leaves unpaid
    Given the customer has "300.00" GBP of credit on their account
    And the customer made a one-off card payment of "600.00" GBP before the order existed
    When an order for "900.00" GBP is placed
    Then the order is paid with "300.00" GBP of credit and "600.00" GBP by card
    And the customer has "0.00" GBP of credit left
    And the order shows as "paid"

  Scenario: News of a card payment arriving twice does not pay the order twice
    Given an order for "900.00" GBP is awaiting payment
    When the customer makes a one-off card payment of "900.00" GBP
    Then the order has "0.00" GBP unpaid
    When news of the one-off card payment arrives again
    Then nothing more happens
    And the order has "0.00" GBP unpaid

  Scenario: A declined card payment asks the customer for another way to pay
    Whenever collecting payment reaches a dead end, the customer is asked for another way to
    pay, and businesses build their reminders on that. A declined card is the commonest dead
    end.

    Given an order for "900.00" GBP is awaiting payment
    When a one-off card payment of "900.00" GBP is declined
    Then the customer is asked for another way to pay
    And the order has "900.00" GBP unpaid

  Scenario: A decline arriving twice asks for another way to pay only once
    Given an order for "900.00" GBP is awaiting payment
    And a one-off card payment of "900.00" GBP was declined
    When news of the decline arrives again
    Then nothing more happens

  Scenario: A declined card authorisation asks the customer for another way to pay
    Given an order for "900.00" GBP is awaiting payment
    And a card payment of "900.00" GBP is waiting to be authorised
    When the card provider declines the authorisation
    Then the customer is asked for another way to pay
    And the order has "900.00" GBP unpaid

  Scenario: Suspending the order's settlement cancels its payment deadline
    You can suspend an order's settlement to stop collecting payment for a while, for example
    while a lender considers finance. The order's settlement follows what the order records.

    Given an order for "900.00" GBP is awaiting payment
    When you suspend the order's settlement
    Then the order's settlement is suspended
    And the payment deadline is cancelled

  Scenario: Resuming the order's settlement sets a new deadline from the day you resume
    Given an order for "900.00" GBP is awaiting payment
    And you suspend the order's settlement
    When you resume the order's settlement 3 days later
    Then the order's settlement is resumed
    And a new payment deadline is set 7 days after the resume
    And the customer is not asked for another way to pay

  Scenario: A suspension that arrives again after the resume changes nothing
    Given an order for "900.00" GBP is awaiting payment
    And you suspend the order's settlement
    And you resume the order's settlement 3 days later
    When the suspension arrives again
    Then nothing more happens
    And the order's settlement is resumed

  Scenario: A resume that arrives again after a later suspension sets no deadline
    Given an order for "900.00" GBP is awaiting payment
    And you suspend the order's settlement
    And you resume the order's settlement 3 days later
    And you suspend the order's settlement
    When the resume arrives again
    Then nothing more happens
    And the order's settlement is suspended

  Scenario: After an advance pays part of the order, resuming sets a new deadline for the rest
    The advance pays only part of the order, so once you resume, the rest is collected under
    a new deadline.

    Given an order for "900.00" GBP is awaiting payment
    And you suspend the order's settlement
    And the lender advances "600.00" GBP for the order
    When you resume the order's settlement 3 days later
    Then a new payment deadline is set 7 days after the resume
    And the order has "300.00" GBP unpaid

  Scenario: A deadline that passes just as you suspend does not expire the order
    The order will not expire while its settlement is suspended. So a deadline that passes
    before the order's settlement hears of the suspension ends nothing, and the order waits
    until you resume.

    Given an order for "900.00" GBP is awaiting payment
    When you suspend the order's settlement just as its payment deadline passes
    Then the order refuses to expire
    And the order's settlement is suspended
    When you resume the order's settlement 3 days later
    Then a new payment deadline is set 7 days after the resume

  Scenario: A resume that arrives before its suspension restarts collection from the resume
    The deadline passes just as you suspend, so the order refuses to expire. You resume, and
    news of the resume arrives before news of the suspension. The order is still open and
    unpaid, so collection starts again under a deadline from the resume. The suspension
    arrives late, is older than the resume, and changes nothing.

    Given an order for "900.00" GBP is awaiting payment
    When you suspend the order's settlement just as its payment deadline passes, and news of the suspension is delayed
    Then the order refuses to expire
    When you resume the order's settlement 3 days later
    Then a new payment deadline is set 7 days after the resume
    And the order's settlement is resumed
    When the delayed suspension finally arrives
    Then nothing more happens
    And the order's settlement is resumed

  Scenario: After a resume, a card payment pays for the order
    Given an order for "900.00" GBP is awaiting payment
    And you suspend the order's settlement
    And you resume the order's settlement 3 days later
    When the customer makes a one-off card payment of "900.00" GBP
    Then the order has "0.00" GBP unpaid
    And the order shows as "paid"
    And the order's settlement is still watching for payments

  Scenario: An advance on a suspended order does not resume collection
    Given an order for "900.00" GBP is awaiting payment
    And you suspend the order's settlement
    When the lender advances "900.00" GBP for the order
    Then the order's settlement is waiting for the allocation
    And the order's settlement is still open
    And the order's settlement is still suspended

  Scenario: An order still unpaid when its payment deadline passes expires
    Given an order for "900.00" GBP is awaiting payment
    When the payment deadline passes
    Then the order has expired
    And the order's settlement is closed

  Scenario: An order paid just as its deadline passes can be paid again after a chargeback
    Given an order for "900.00" GBP is awaiting payment
    And news that the order is paid is delayed
    And the customer has paid "900.00" GBP by card
    When the payment deadline passes
    Then the order refuses to expire
    And the order shows as "paid"
    And the order's settlement is still open
    When the news that the order is paid arrives
    Then the order's settlement is still watching for payments
    When the customer's bank charges the payment back
    And the reversal is confirmed
    Then the order shows as "placed"
    When the customer makes a one-off card payment of "900.00" GBP
    Then the order has "0.00" GBP unpaid
    And the order shows as "paid"

  Scenario: A deadline cancelled by a suspension does nothing if it goes off anyway
    Given an order for "900.00" GBP is awaiting payment
    And you suspend the order's settlement
    When the cancelled payment deadline goes off anyway
    Then nothing more happens

  Scenario: A problem in a payout report is passed to a person, never fixed automatically
    A settlement report is the payment provider's statement of a payout: what it paid the
    merchant and which payments that covers.

    Given a settlement report from stripe has been received
    When a line in the report is found to match no payment
    Then the problem is passed to someone to investigate
    And they are shown the whole unmatched line
    And nothing is done to fix it automatically

  Scenario: The same problem reported twice is passed on only once
    Given a settlement report from stripe has been received
    And a line in the report was found to match no payment
    When the same unmatched line is reported again
    Then nothing more happens

  Scenario: Each separate problem in one report is passed on separately
    Given a settlement report from stripe has been received
    And a line in the report was found to match no payment
    When the payout is found not to match the report
    Then the problem is passed to someone to investigate
    And 2 problems have been passed on in total

  Scenario: Capturing an authorised card payment pays for the order like any other payment
    An authorisation holds money on the customer's card. Capturing it takes the money.

    Given an order for "900.00" GBP is awaiting payment
    And a card payment of "900.00" GBP is authorised for the order
    When the authorised payment is captured
    Then the order has "0.00" GBP unpaid
    And the order is marked as "paid"
    And the authorisation's time limit is cancelled

  Scenario: Capturing part of an authorisation keeps its time limit for the rest
    Given an order for "900.00" GBP is awaiting payment
    And a card payment of "900.00" GBP is authorised for the order
    When "400.00" GBP of the authorised payment is captured
    Then the order has "500.00" GBP unpaid
    And the authorisation's time limit still stands

  Scenario: News of a capture arriving twice does not pay the order twice
    Given an order for "900.00" GBP is awaiting payment
    And a card payment of "900.00" GBP is authorised for the order
    When the authorised payment is captured
    And news of the capture arrives again
    Then nothing more happens
    And the order has "0.00" GBP unpaid

  Scenario: An authorisation that nothing was captured from expires when its time runs out
    Given an order for "900.00" GBP is awaiting payment
    And a card payment of "900.00" GBP is authorised for the order
    When the authorisation's time limit passes
    Then the authorisation has expired

  Scenario: Cancelling the order releases the money the authorisation is holding
    Given an order for "900.00" GBP is awaiting payment
    And a card payment of "900.00" GBP is authorised for the order
    When the order is cancelled
    Then the money held on the card is released

  Scenario: A confirmed direct debit pays for the order just as a card payment does
    Given an order for "900.00" GBP is awaiting payment
    And a direct debit of "900.00" GBP has been submitted for the order
    When the direct debit is confirmed
    Then the order has "0.00" GBP unpaid
    And the order is marked as "paid"
    And the time limit for confirming it is cancelled

  Scenario: A late direct debit is flagged, and still pays the order when it is confirmed
    Given an order for "900.00" GBP is awaiting payment
    And a direct debit of "900.00" GBP has been submitted for the order
    When the time limit for confirming the direct debit passes
    Then someone is told the direct debit is overdue
    And nothing is taken off the order
    When the direct debit is confirmed 9 days later
    Then the order has "0.00" GBP unpaid

  Scenario: A chargeback takes the payment back off the order, as a clawback does
    A chargeback is the customer's bank taking a card payment back from the merchant.

    Given an order for "900.00" GBP is awaiting payment
    And the customer has paid "900.00" GBP by card
    When the customer's bank charges the payment back
    Then the order has "900.00" GBP unpaid
    And the business has not been told of the chargeback yet
    When the reversal is confirmed
    Then the business is told of the chargeback

  Scenario: A refund takes nothing off the order until the provider has paid it out
    Given an order for "900.00" GBP is awaiting payment
    And the customer has paid "900.00" GBP by card
    When the customer asks for a refund of "300.00" GBP
    Then the order has "0.00" GBP unpaid
    And nothing is taken off the order

  Scenario: A refund that has been paid out is taken off the order
    Given an order for "900.00" GBP is awaiting payment
    And the customer has paid "900.00" GBP by card
    And the customer asks for a refund of "300.00" GBP
    When the payment provider pays the refund out
    Then the order has "300.00" GBP unpaid
    When the reversal is confirmed
    Then the business is told the "300.00" GBP refund is complete

  Scenario: Refunding part of the advance to the lender takes that much off the order
    Given an order for "900.00" GBP is awaiting payment
    And the lender advances "900.00" GBP for the order
    When "200.00" GBP of the advance is refunded to the lender
    Then the order has "200.00" GBP unpaid
    When the reversal is confirmed
    Then the business is told "200.00" GBP went back to the lender

  Scenario: When the lender ends the agreement early, the business is told what was refunded and what is owed again
    Of what the lender takes back, part undoes the sale and the rest is owed again by the
    customer.

    Given an order for "900.00" GBP is awaiting payment
    And the lender advances "900.00" GBP for the order
    When the lender ends the agreement early and takes back "500.00" GBP, of which "300.00" GBP undoes the sale
    And the reversal is confirmed
    Then the order has "500.00" GBP unpaid
    And the business is told "300.00" GBP of the order was refunded and "200.00" GBP is owed again

  Scenario: After a default, the business waives what the customer still owes
    The customer defaults and the lender takes back its advance. Part of the sale is undone
    and the rest is owed again. Whether to collect that rest is the business's decision, so
    it is only reported. Here the business waives it, which means deciding not to collect
    it. The 750.00 still unpaid afterwards is the refunded part, not money owed.

    Given an order for "900.00" GBP is awaiting payment
    And a deposit of "100.00" GBP has already been put towards the order
    And the lender advances "800.00" GBP for the order
    When the lender ends the agreement early because the customer "defaulted" and takes back "800.00" GBP, of which "750.00" GBP undoes the sale
    And the reversal is confirmed
    Then the order has "800.00" GBP unpaid
    And the business is told the customer "defaulted", "750.00" GBP of the order was refunded and "50.00" GBP is owed again
    When the business waives the "50.00" GBP shortfall on the order
    Then the waiver is booked as a "shortfall_waiver" transaction of "50.00" GBP
    And the waiver is booked as "Dr waivers / Cr accounts_receivable"
    And the order has "750.00" GBP unpaid

  Scenario: A shortfall the business chooses not to collect is waived, not written off
    A waiver is a decision, so it is booked to waivers and not to bad_debt. It covers what
    the order owes after the lender's clawback, so the order is fully paid again.

    Given an order for "900.00" GBP is awaiting payment
    And the lender advances "900.00" GBP for the order
    When the lender claws back "200.00" GBP
    And the reversal is confirmed
    And the business waives the "200.00" GBP shortfall on the order
    Then the waiver is booked as a "shortfall_waiver" transaction of "200.00" GBP
    And the waiver is booked as "Dr waivers / Cr accounts_receivable"
    And the order has "0.00" GBP unpaid

  Scenario: Winning a dispute puts the money back on the order
    Given an order for "900.00" GBP is awaiting payment
    And the customer has paid "900.00" GBP by card
    And the customer's bank charges the payment back
    And the reversal is confirmed
    When the dispute is decided in the merchant's favour
    Then the order has "0.00" GBP unpaid
    And the business is told the dispute is closed

  Scenario: A card payment after a lender's clawback pays for the order again
    Once the order is paid, its settlement stops collecting but keeps watching for payments
    that name the order, until the order is completed or refunded. A chargeback or a clawback
    can take money back after the order is paid, and the customer's next card payment then
    pays for it again. No more is put towards an order than it owes, so anything extra is
    recorded as an overpayment.

    Given an order for "1000.00" GBP is awaiting payment
    And the customer makes a one-off card payment of "100.00" GBP
    And the lender advances "900.00" GBP for the order
    And the order is marked as "paid"
    When the lender claws back "900.00" GBP
    And the reversal is confirmed
    Then the order shows as "partially_paid"
    When the customer makes a one-off card payment of "900.00" GBP
    Then the order has "0.00" GBP unpaid
    And the order shows as "paid"

  Scenario: A card payment after a lost indemnity claim pays for the order again
    An indemnity claim is the direct debit version of a chargeback.

    Given an order for "900.00" GBP is awaiting payment
    And a direct debit of "900.00" GBP has been submitted for the order
    And the direct debit is confirmed
    When the payer's bank raises an indemnity claim
    And the reversal is confirmed
    And the dispute is decided against the merchant
    Then the order shows as "placed"
    When the customer makes a one-off card payment of "900.00" GBP
    Then the order has "0.00" GBP unpaid
    And the order shows as "paid"

  Scenario: After a chargeback, no new deadline is set and no credit is used
    Given an order for "900.00" GBP is awaiting payment
    And the customer has paid "900.00" GBP by card
    And the customer has "300.00" GBP of credit on their account
    When the customer's bank charges the payment back
    And the reversal is confirmed
    Then the order shows as "placed"
    And no new payment deadline is set
    And the customer has "300.00" GBP of credit left
    And the order's settlement is still watching for payments

  Scenario: A dispute won after the customer paid again is an overpayment, not a second payment
    Given an order for "900.00" GBP is awaiting payment
    And the customer has paid "900.00" GBP by card
    And the customer's bank charges the payment back
    And the reversal is confirmed
    And the customer makes a one-off card payment of "900.00" GBP
    When the dispute is decided in the merchant's favour
    Then "900.00" GBP is recorded as an overpayment
    And the order shows as "paid"

  Scenario: A second payment for a paid order is recorded as an overpayment
    Given an order for "900.00" GBP is awaiting payment
    And the customer makes a one-off card payment of "900.00" GBP
    When the customer makes a one-off card payment of "100.00" GBP
    Then "100.00" GBP is recorded as an overpayment
    And the order shows as "paid"

  Scenario: When the provider reverses a refund, the money goes back on the order and it is paid again
    The provider can fail a refund after paying it out, for example when the card it went to
    is closed. The money is back with the merchant, so what the refund took off the order is
    put back, and the order is paid again. The customer is still owed the money, and how to
    pay them is up to you.

    Given an order for "900.00" GBP is awaiting payment
    And the customer has paid "900.00" GBP by card
    And the customer asks for a refund of "900.00" GBP
    And the payment provider pays the refund out
    And the reversal is confirmed
    And the order shows as "refunded"
    When the payment provider reverses the refund
    And the restoration is confirmed
    Then the order has "0.00" GBP unpaid
    And the business is told "900.00" GBP was put back when the refund was reversed
    And the order shows as "paid"

  Scenario: A refunded order never starts collecting payment again
    Given an order for "900.00" GBP is awaiting payment
    And the customer has paid "900.00" GBP by card
    And the customer asks for a refund of "300.00" GBP
    When the payment provider pays the refund out
    And the reversal is confirmed
    Then the business is told the "300.00" GBP refund is complete
    And the order shows as "partially_refunded"
    And no new payment deadline is set
    And the order's settlement is closed
    When the customer makes a one-off card payment of "300.00" GBP
    Then the order has "300.00" GBP unpaid
    And the order shows as "partially_refunded"

  Scenario: Completing the order closes its settlement
    Given an order for "900.00" GBP is awaiting payment
    And the customer makes a one-off card payment of "900.00" GBP
    Then the order's settlement is still open
    When the order is completed
    Then the order's settlement is closed

  Scenario: Expiring an order yourself after a chargeback closes its settlement
    Given an order for "900.00" GBP is awaiting payment
    And the customer has paid "900.00" GBP by card
    And the customer's bank charges the payment back
    And the reversal is confirmed
    And the order shows as "placed"
    When you expire the order yourself
    Then the order's settlement is closed
    When the customer makes a one-off card payment of "900.00" GBP
    Then the order has "900.00" GBP unpaid
    And the order shows as "expired"

  Scenario: Cancelling an order after a chargeback closes its settlement
    Given an order for "900.00" GBP is awaiting payment
    And the customer has paid "900.00" GBP by card
    And the customer's bank charges the payment back
    And the reversal is confirmed
    And the order shows as "placed"
    When the order is cancelled
    Then the order's settlement is closed
    When the customer makes a one-off card payment of "900.00" GBP
    Then the order has "900.00" GBP unpaid
    And the order shows as "cancelled"

  Scenario: An order whose dispute was won can still be completed and closed
    Given an order for "900.00" GBP is awaiting payment
    And the customer makes a one-off card payment of "900.00" GBP
    And the customer's bank charges the payment back
    And the reversal is confirmed
    When the dispute is decided in the merchant's favour
    Then the order has "0.00" GBP unpaid
    And the order shows as "paid"
    When the order is completed
    Then the order's settlement is closed

  Scenario: A direct debit confirmed after its order was cancelled does not pay for it
    A direct debit is confirmed days after it is submitted, so the order can be cancelled
    while the money is still on its way. Cancelling the order stops anything more being put
    towards it, so when the direct debit is confirmed, the money is recorded as an
    overpayment for you to give back or keep as credit.

    Given an order for "900.00" GBP is awaiting payment
    And a direct debit of "900.00" GBP has been submitted for the order
    When the order is cancelled
    And the direct debit is confirmed
    Then the order has "900.00" GBP unpaid
    And "900.00" GBP is recorded as an overpayment
    And the order shows as "cancelled"

  Scenario: An order paid by a deposit and an advance is refunded once both are given back
    The customer paid a deposit by card and a lender advanced the rest, then the sale is
    undone. The deposit is refunded to the card, which makes the order partly refunded.
    The advance is refunded to the lender. Because that is a refund and not a clawback, you
    add it to the order's refunded total, and the order becomes fully refunded.

    Given an order for "900.00" GBP is awaiting payment
    And the customer has paid "100.00" GBP by card
    And the lender advances "800.00" GBP for the order
    And the advance's allocation is confirmed and the order is marked paid
    And the order shows as "paid"
    And the customer asks for a refund of "100.00" GBP
    And the payment provider pays the refund out
    And the reversal is confirmed
    And the order shows as "partially_refunded"
    When "800.00" GBP of the advance is refunded to the lender
    And the reversal is confirmed
    Then the order has "900.00" GBP unpaid
    And the order shows as "refunded"
