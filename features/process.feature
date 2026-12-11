Feature: Process managers coordinate across contexts
  Aggregates guard local invariants; sagas sequence several of them. They are
  correlated from message headers, timed through the DeadlineScheduler port,
  compensate rather than roll back, and tolerate at-least-once redelivery.

  Scenario: A lender's advance pays the order through ordinary allocation
    Given an order of "900.00" GBP awaiting payment
    When the lender advances "900.00" GBP for that order
    Then the lender advance is allocated to the order's obligation
    And the order's allocation has "0.00" GBP remaining
    And the financed order state is "paid"

  Scenario: The lender advance saga waits for the allocation before it finishes
    Given an order of "900.00" GBP awaiting payment
    When the lender advances "900.00" GBP for that order
    Then the lender advance saga is still awaiting its allocation
    And the settlement process is awaiting its allocation
    When the allocation confirms the advance
    Then the lender advance saga is complete

  Scenario: The order being paid stops its settlement process collecting
    Given an order of "900.00" GBP awaiting payment
    And the lender advances "900.00" GBP for that order
    When the allocation confirms the advance and the order is marked paid
    Then the settlement process is still following payments
    When the order is completed
    Then the settlement process is complete

  Scenario: A deposit plus a lender's advance settle one order between them
    Given an order of "900.00" GBP awaiting payment
    And a captured payment of "100.00" GBP is allocated to the order
    When the lender advances "800.00" GBP for that order
    Then the order's allocation has "0.00" GBP remaining
    And the financed order state is "paid"

  Scenario: One advance spanning two orders is split, never doubled
    Given an order of "500.00" GBP awaiting payment
    And a second order of "300.00" GBP awaiting payment
    When the lender advances "800.00" GBP for both orders
    Then the order's allocation has "0.00" GBP remaining
    And the second order's allocation has "0.00" GBP remaining

  Scenario: A redelivered funding message does not allocate the advance twice
    Given an order of "900.00" GBP awaiting payment
    When the lender advances "900.00" GBP for that order
    And the funding message is redelivered
    Then the saga decides nothing further
    And the order's allocation has "0.00" GBP remaining

  Scenario: A clawback reverses the advance's allocation, mirroring a chargeback
    Given an order of "900.00" GBP awaiting payment
    And the lender advances "900.00" GBP for that order
    When the lender claws the advance back
    Then the advance's allocation is reversed
    And the order's allocation has "900.00" GBP remaining

  Scenario: The downstream business event waits for the reversal to be confirmed
    Given an order of "900.00" GBP awaiting payment
    And the lender advances "900.00" GBP for that order
    When the lender claws the advance back
    Then no business event has been raised yet
    When the allocation confirms the reversal
    Then a business event is raised for downstream action

  Scenario: A partial clawback leaves the rest of the advance allocated
    Given an order of "900.00" GBP awaiting payment
    And the lender advances "900.00" GBP for that order
    When the lender claws back "400.00" GBP
    Then the order's allocation has "400.00" GBP remaining

  Scenario: A redelivered clawback does not reverse twice
    Given an order of "900.00" GBP awaiting payment
    And the lender advances "900.00" GBP for that order
    When the lender claws the advance back
    And the clawback message is redelivered
    Then the saga decides nothing further
    And the order's allocation has "900.00" GBP remaining

  Scenario: The customer's own credit funds the order before any gateway is asked
    Given the customer holds "900.00" GBP of internal credit
    And an order of "900.00" GBP awaiting payment
    Then "900.00" GBP of internal credit is applied to the order
    And the order's allocation has "0.00" GBP remaining
    And the collected order state is "paid"
    And the customer has "0.00" GBP of internal credit left

  Scenario: A part-covered order is charged for the remainder only
    Given the customer holds "300.00" GBP of internal credit
    And an order of "900.00" GBP awaiting payment
    Then "300.00" GBP of internal credit is applied to the order
    And the order's allocation has "600.00" GBP remaining
    And the collected order state is "partially_paid"
    When an instant card payment of "600.00" GBP is captured for that order
    Then the order is funded by "300.00" GBP of balance and "600.00" GBP of gateway charge
    And the collected order state is "paid"

  Scenario: The draw never exceeds what the order is actually for
    Given the customer holds "2000.00" GBP of internal credit
    And an order of "900.00" GBP awaiting payment
    Then "900.00" GBP of internal credit is applied to the order
    And the customer has "1100.00" GBP of internal credit left

  Scenario: An order for a customer with no credit is collected by gateway alone
    Given an order of "900.00" GBP awaiting payment
    Then no internal credit was drawn on
    When an instant card payment of "900.00" GBP is captured for that order
    Then the order's allocation has "0.00" GBP remaining
    And the collected order state is "paid"

  # A one-shot charge has no authorization and no mandate, so neither AuthCaptureProcess
  # nor DirectDebitCollectionProcess follows it. The settlement saga owns its allocation;
  # without it, the money would reach no obligation.

  Scenario: A capture that outran its own order still funds it once placement arrives
    Given an instant card payment of "900.00" GBP was captured before the order existed
    When an order of "900.00" GBP awaiting payment
    Then the order's allocation has "0.00" GBP remaining
    And the collected order state is "paid"

  Scenario: A draw that yielded its message to early money is still put, on the remainder
    Given the customer holds "300.00" GBP of internal credit
    And an instant card payment of "600.00" GBP was captured before the order existed
    When an order of "900.00" GBP awaiting payment
    Then the order is funded by "300.00" GBP of balance and "600.00" GBP of gateway charge
    And the customer has "0.00" GBP of internal credit left
    And the collected order state is "paid"

  Scenario: A redelivered instant capture does not allocate the money twice
    Given an order of "900.00" GBP awaiting payment
    When an instant card payment of "900.00" GBP is captured for that order
    Then the order's allocation has "0.00" GBP remaining
    When the instant capture webhook is redelivered
    Then the saga decides nothing further
    And the order's allocation has "0.00" GBP remaining

  # FallbackPaymentMethodRequested is the business hook every collection dead end
  # fires, and a consumer builds its dunning on that promise. It has to hold
  # for a declined card too — the commonest dead end of the four.

  Scenario: A declined card payment asks the customer for another way to pay
    Given an order of "900.00" GBP awaiting payment
    When an instant card payment of "900.00" GBP is declined for that order
    Then a fallback payment method is requested
    And the order's allocation has "900.00" GBP remaining

  Scenario: A redelivered decline asks for a fallback only once
    Given an order of "900.00" GBP awaiting payment
    And an instant card payment of "900.00" GBP was declined for that order
    When the decline webhook is redelivered
    Then the saga decides nothing further

  Scenario: A declined authorization asks the customer for another way to pay
    Given an order of "900.00" GBP awaiting payment
    And a card authorization was requested for "900.00" GBP on that order
    When the gateway declines the authorization
    Then a fallback payment method is requested
    And the order's allocation has "900.00" GBP remaining

  # Suspending and resuming collection are your calls on the order, for example while a
  # lender considers finance. The settlement process follows what the order records.

  Scenario: Suspending the order's settlement cancels the payment deadline
    Given an order of "900.00" GBP awaiting payment
    When you suspend the order's settlement
    Then the order's settlement is suspended
    And the pending payment deadline is cancelled

  Scenario: Resuming the order's settlement re-arms the deadline from the resume
    Given an order of "900.00" GBP awaiting payment
    And you suspend the order's settlement
    When you resume the order's settlement 3 days later
    Then the order's settlement is resumed
    And a payment deadline is scheduled 7 days after the resume
    And no fallback payment method is requested

  Scenario: A suspension delivered again after the resume changes nothing
    Given an order of "900.00" GBP awaiting payment
    And you suspend the order's settlement
    And you resume the order's settlement 3 days later
    When the suspension is delivered again
    Then the saga decides nothing further
    And the order's settlement is resumed

  Scenario: A resume delivered again after a later suspension re-arms nothing
    Given an order of "900.00" GBP awaiting payment
    And you suspend the order's settlement
    And you resume the order's settlement 3 days later
    And you suspend the order's settlement
    When the resume is delivered again
    Then the saga decides nothing further
    And the order's settlement is suspended

  Scenario: A resume after a part-funding advance re-arms the deadline
    The advance pays only part of the order, so what it leaves is collected again once
    you resume, under a fresh deadline.

    Given an order of "900.00" GBP awaiting payment
    And you suspend the order's settlement
    And the lender advances "600.00" GBP for that order
    When you resume the order's settlement 3 days later
    Then a payment deadline is scheduled 7 days after the resume
    And the order's allocation has "300.00" GBP remaining

  Scenario: A deadline that fires as you suspend expires nothing
    The order refuses to expire while its settlement is suspended, so a deadline that
    fires before the settlement process hears of the suspension ends nothing, and the
    order is held until you resume it.

    Given an order of "900.00" GBP awaiting payment
    When you suspend the order's settlement as its payment deadline fires
    Then the order refused the expiry
    And the order's settlement is suspended
    When you resume the order's settlement 3 days later
    Then a payment deadline is scheduled 7 days after the resume

  Scenario: A resume that reaches the sagas before its suspension collects again from the resume
    The deadline fires as you suspend, so the order refuses the expiry. You resume, and the
    resume reaches the settlement process before the suspension does. The order is live and
    owed, so it is collected again under a deadline from the resume, and the late suspension,
    older than the resume, changes nothing.

    Given an order of "900.00" GBP awaiting payment
    When you suspend the order's settlement as its payment deadline fires, and the sagas hear of it late
    Then the order refused the expiry
    When you resume the order's settlement 3 days later
    Then a payment deadline is scheduled 7 days after the resume
    And the order's settlement is resumed
    When the suspension finally reaches the sagas
    Then the saga decides nothing further
    And the order's settlement is resumed

  Scenario: After a resume, a card payment pays the order
    Given an order of "900.00" GBP awaiting payment
    And you suspend the order's settlement
    And you resume the order's settlement 3 days later
    When an instant card payment of "900.00" GBP is captured for that order
    Then the order's allocation has "0.00" GBP remaining
    And the collected order state is "paid"
    And the settlement process is still following payments

  Scenario: An advance hands the remainder to allocation without resuming collection
    Given an order of "900.00" GBP awaiting payment
    And you suspend the order's settlement
    When the lender advances "900.00" GBP for that order
    Then the settlement process is awaiting its allocation
    And the settlement process is not complete
    And the order's settlement is still suspended

  Scenario: An expired payment deadline expires the order
    Given an order of "900.00" GBP awaiting payment
    When the payment deadline fires
    Then the order has expired
    And the settlement process is complete

  Scenario: A deadline firing as the order is paid leaves the order to be paid again after a fall-back
    Given an order of "900.00" GBP awaiting payment
    And the order's paid event is slow to reach the sagas
    And a card payment of "900.00" GBP captured for that order
    When the payment deadline fires
    Then the order refused the expiry
    And the collected order state is "paid"
    And the settlement process is not complete
    When the order's paid event reaches the sagas
    Then the settlement process is still following payments
    When the scheme charges the payment back
    And the allocation confirms the reversal
    Then the collected order state is "placed"
    When an instant card payment of "900.00" GBP is captured for that order
    Then the order's allocation has "0.00" GBP remaining
    And the collected order state is "paid"

  Scenario: A deadline cancelled by a suspension expires nothing when it fires late
    Given an order of "900.00" GBP awaiting payment
    And you suspend the order's settlement
    When the original payment deadline fires late
    Then the saga decides nothing further

  Scenario: A settlement discrepancy is escalated, never resolved
    Given an ingested settlement report
    When an unmatched line is detected
    Then the discrepancy is escalated for investigation
    And the escalation carries the whole unmatched line
    And no command is issued to resolve it

  Scenario: A redelivered discrepancy does not escalate twice
    Given an ingested settlement report
    And an unmatched line was detected
    When the same discrepancy is redelivered
    Then the saga decides nothing further

  Scenario: Every distinct discrepancy in one report gets its own escalation
    Given an ingested settlement report
    And an unmatched line was detected
    When a payout mismatch is detected
    Then the discrepancy is escalated for investigation
    And 2 discrepancies have been escalated in total

  Scenario: A captured authorization funds the order exactly like any other payment
    Given an order of "900.00" GBP awaiting payment
    And a card authorization of "900.00" GBP for that order
    When the gateway captures the authorization
    Then the order's allocation has "0.00" GBP remaining
    And the financed order state is "paid"
    And the authorization window is cancelled

  Scenario: A partial capture leaves the authorization window armed for the rest
    Given an order of "900.00" GBP awaiting payment
    And a card authorization of "900.00" GBP for that order
    When the gateway captures "400.00" GBP of the authorization
    Then the order's allocation has "500.00" GBP remaining
    And the authorization window is still armed

  Scenario: A redelivered capture webhook does not allocate the money twice
    Given an order of "900.00" GBP awaiting payment
    And a card authorization of "900.00" GBP for that order
    When the gateway captures the authorization
    And the capture webhook is redelivered
    Then the saga decides nothing further
    And the order's allocation has "0.00" GBP remaining

  Scenario: An authorization nothing was captured under is expired when its window fires
    Given an order of "900.00" GBP awaiting payment
    And a card authorization of "900.00" GBP for that order
    When the authorization window fires
    Then the coordinated payment's state is "authorization_expired"

  Scenario: Cancelling the order releases the funds the authorization is holding
    Given an order of "900.00" GBP awaiting payment
    And a card authorization of "900.00" GBP for that order
    When the order is cancelled
    Then the coordinated payment's state is "voided"

  Scenario: A confirmed direct debit settles the order exactly as a card charge does
    Given an order of "900.00" GBP awaiting payment
    And a direct debit collection of "900.00" GBP submitted for that order
    When the scheme confirms the collection
    Then the order's allocation has "0.00" GBP remaining
    And the financed order state is "paid"
    And the confirmation window is cancelled

  Scenario: An overdue confirmation is escalated, and a late confirmation still lands
    Given an order of "900.00" GBP awaiting payment
    And a direct debit collection of "900.00" GBP submitted for that order
    When the confirmation window fires
    Then an overdue confirmation is escalated
    And no compensating command is issued
    When the scheme confirms the collection 9 days later
    Then the order's allocation has "0.00" GBP remaining

  Scenario: A chargeback reverses the payment's allocation, mirroring a clawback
    Given an order of "900.00" GBP awaiting payment
    And a card payment of "900.00" GBP captured for that order
    When the scheme charges the payment back
    Then the order's allocation has "900.00" GBP remaining
    And no chargeback business event has been raised yet
    When the allocation confirms the reversal
    Then a chargeback business event is raised

  Scenario: A refund reverses nothing until the gateway has actually paid it out
    Given an order of "900.00" GBP awaiting payment
    And a card payment of "900.00" GBP captured for that order
    When a refund of "300.00" GBP is requested against that payment
    Then the order's allocation has "0.00" GBP remaining
    And no compensating command is issued

  Scenario: A paid-out refund reverses the allocation it undoes
    Given an order of "900.00" GBP awaiting payment
    And a card payment of "900.00" GBP captured for that order
    And a refund of "300.00" GBP is requested against that payment
    When the gateway pays the refund out
    Then the order's allocation has "300.00" GBP remaining
    When the allocation confirms the reversal
    Then the refund is settled for "300.00" GBP

  Scenario: A refund to the lender reverses that much of the advance's allocation
    Given an order of "900.00" GBP awaiting payment
    And the lender advances "900.00" GBP for that order
    When "200.00" GBP of the advance is refunded to the lender
    Then the order's allocation has "200.00" GBP remaining
    When the allocation confirms the reversal
    Then a lender return business event is raised for "200.00" GBP

  Scenario: An early ending reverses the lender's whole figure and reports both of its parts
    Given an order of "900.00" GBP awaiting payment
    And the lender advances "900.00" GBP for that order
    When the lender ends the agreement early, taking back "500.00" GBP of which "300.00" GBP undoes the sale
    And the allocation confirms the reversal
    Then the order's allocation has "500.00" GBP remaining
    And a business event says "300.00" GBP of the order was refunded and "200.00" GBP is owed again

  # The 799.50 that allocation still shows after the waiver is the refunded part, not money owed.
  Scenario: A default undoes part of the sale and the business waives what is still owed
    The lender takes back its figure. Part of the sale is undone and the rest is owed again.
    Whether to collect that rest is the business's decision, so the saga only reports it;
    here the business waives it.

    Given an order of "900.00" GBP awaiting payment
    And a captured payment of "100.00" GBP is allocated to the order
    And the lender advances "800.00" GBP for that order
    When the lender ends the agreement early because it "defaulted", taking back "800.00" GBP under reference "DEF-1", of which "799.50" GBP undoes the sale
    And the allocation confirms the reversal
    Then the order's allocation has "800.00" GBP remaining
    And a business event says the ending was "defaulted", "799.50" GBP of the order was refunded and "0.50" GBP is owed again
    When the business waives the "0.50" GBP shortfall on the order
    Then the waiver is booked as a "shortfall_waiver" transaction of "0.50" GBP
    And the waiver is booked as "Dr waivers / Cr accounts_receivable"
    And the order's allocation has "799.50" GBP remaining

  Scenario: A shortfall the business chooses not to collect is waived, not written off
    A waiver is a decision, so it posts to waivers and not to bad_debt. It closes what the
    order owes after the lender's clawback, so the order's allocation reads as complete.

    Given an order of "900.00" GBP awaiting payment
    And the lender advances "900.00" GBP for that order
    When the lender claws back "200.00" GBP
    And the allocation confirms the reversal
    And the business waives the "200.00" GBP shortfall on the order
    Then the waiver is booked as a "shortfall_waiver" transaction of "200.00" GBP
    And the waiver is booked as "Dr waivers / Cr accounts_receivable"
    And the order's allocation has "0.00" GBP remaining

  Scenario: A dispute resolved in the merchant's favour puts the money back
    Given an order of "900.00" GBP awaiting payment
    And a card payment of "900.00" GBP captured for that order
    And the scheme charges the payment back
    And the allocation confirms the reversal
    When the scheme resolves the dispute in the merchant's favour
    Then the order's allocation has "0.00" GBP remaining
    And the dispute is reported closed

  # Once the order is paid, settlement stops collecting but keeps following one-shot payments
  # that name the order, until the order is completed or refunded. A chargeback or a clawback
  # can take funding back after payment, and the customer's next card payment then pays the
  # order again. Allocation caps every offer, so a payment beyond what is owed is an overpayment.

  Scenario: A card payment after a lender clawback pays the order again
    Given an order of "610.00" GBP awaiting payment
    And an instant card payment of "61.00" GBP is captured for that order
    And the lender advances "549.00" GBP for that order
    And the financed order state is "paid"
    When the lender claws back "549.00" GBP
    And the allocation confirms the reversal
    Then the collected order state is "partially_paid"
    When an instant card payment of "549.00" GBP is captured for that order
    Then the order's allocation has "0.00" GBP remaining
    And the collected order state is "paid"

  Scenario: A card payment after a lost indemnity claim pays the order again
    Given an order of "900.00" GBP awaiting payment
    And a direct debit collection of "900.00" GBP submitted for that order
    And the scheme confirms the collection
    When the payer's bank raises an indemnity claim
    And the allocation confirms the reversal
    And the scheme resolves the dispute against the merchant
    Then the collected order state is "placed"
    When an instant card payment of "900.00" GBP is captured for that order
    Then the order's allocation has "0.00" GBP remaining
    And the collected order state is "paid"

  Scenario: Re-collection after a reversal arms no deadline and draws no credit
    Given an order of "900.00" GBP awaiting payment
    And a card payment of "900.00" GBP captured for that order
    And the customer holds "300.00" GBP of internal credit
    When the scheme charges the payment back
    And the allocation confirms the reversal
    Then the collected order state is "placed"
    And no payment deadline is scheduled after the reversal
    And the customer has "300.00" GBP of internal credit left
    And the settlement process is still following payments

  Scenario: A dispute won after the customer paid again is an overpayment, not a second payment
    Given an order of "900.00" GBP awaiting payment
    And a card payment of "900.00" GBP captured for that order
    And the scheme charges the payment back
    And the allocation confirms the reversal
    And an instant card payment of "900.00" GBP is captured for that order
    When the scheme resolves the dispute in the merchant's favour
    Then an overpayment of "900.00" GBP is detected
    And the collected order state is "paid"

  Scenario: A second payment for a paid order is recorded as an overpayment
    Given an order of "900.00" GBP awaiting payment
    And an instant card payment of "900.00" GBP is captured for that order
    When an instant card payment of "100.00" GBP is captured for that order
    Then an overpayment of "100.00" GBP is detected
    And the collected order state is "paid"

  Scenario: A refund the provider reverses restores the allocation and the order is paid again
    The provider can fail a refund after it paid out, when the card it went to is closed.
    The money is back with the merchant, so what the refund took out of the order's
    allocation is put back, and the order follows its allocation back to paid. The
    customer is still owed the money: how to pay them is yours to decide.

    Given an order of "900.00" GBP awaiting payment
    And a card payment of "900.00" GBP captured for that order
    And a refund of "900.00" GBP is requested against that payment
    And the gateway pays the refund out
    And the allocation confirms the reversal
    And the collected order state is "refunded"
    When the provider reverses the refund
    And the allocation confirms the restoration
    Then the order's allocation has "0.00" GBP remaining
    And the refund reversal is settled with "900.00" GBP restored
    And the collected order state is "paid"

  Scenario: A refunded order never starts collecting again
    Given an order of "900.00" GBP awaiting payment
    And a card payment of "900.00" GBP captured for that order
    And a refund of "300.00" GBP is requested against that payment
    When the gateway pays the refund out
    And the allocation confirms the reversal
    Then the refund is settled for "300.00" GBP
    And the collected order state is "partially_refunded"
    And no payment deadline is scheduled after the reversal
    And the settlement process is complete
    When an instant card payment of "300.00" GBP is captured for that order
    Then the order's allocation has "300.00" GBP remaining
    And the collected order state is "partially_refunded"

  Scenario: A completed order closes its settlement process
    Given an order of "900.00" GBP awaiting payment
    And an instant card payment of "900.00" GBP is captured for that order
    Then the settlement process is not complete
    When the order is completed
    Then the settlement process is complete

  Scenario: A fallen-back order you expire closes its settlement process
    Given an order of "900.00" GBP awaiting payment
    And a card payment of "900.00" GBP captured for that order
    And the scheme charges the payment back
    And the allocation confirms the reversal
    And the collected order state is "placed"
    When you expire the order yourself
    Then the settlement process is complete
    When an instant card payment of "900.00" GBP is captured for that order
    Then the order's allocation has "900.00" GBP remaining
    And the collected order state is "expired"

  Scenario: A fallen-back order you cancel closes its settlement process
    Given an order of "900.00" GBP awaiting payment
    And a card payment of "900.00" GBP captured for that order
    And the scheme charges the payment back
    And the allocation confirms the reversal
    And the collected order state is "placed"
    When the order is cancelled
    Then the settlement process is complete
    When an instant card payment of "900.00" GBP is captured for that order
    Then the order's allocation has "900.00" GBP remaining
    And the collected order state is "cancelled"

  Scenario: A dispute won after the order was paid still lets the order close its settlement process
    Given an order of "900.00" GBP awaiting payment
    And an instant card payment of "900.00" GBP is captured for that order
    And the scheme charges the payment back
    And the allocation confirms the reversal
    When the scheme resolves the dispute in the merchant's favour
    Then the order's allocation has "0.00" GBP remaining
    And the collected order state is "paid"
    When the order is completed
    Then the settlement process is complete

  Scenario: A collection that confirms after its order was cancelled is not allocated to it
    A direct debit settles days after it is submitted, so the order can be cancelled while
    its collection is still with the scheme. Cancelling the order closes its allocation, so
    when the collection then confirms, the money is recorded as an overpayment for you to
    give back or credit, rather than as payment of an order that no longer exists.

    Given an order of "900.00" GBP awaiting payment
    And a direct debit collection of "900.00" GBP submitted for that order
    When the order is cancelled
    And the scheme confirms the collection
    Then the order's allocation has "900.00" GBP remaining
    And an overpayment of "900.00" GBP is detected
    And the collected order state is "cancelled"

  Scenario: An order paid by a deposit and an advance is refunded once both are given back
    The customer paid a deposit by card and a lender advanced the rest, then the sale is
    undone. The deposit is refunded to the card and the advance is refunded to the lender.
    The deposit's refund marks the order partially refunded. The return names itself a
    refund to the lender, not a clawback, so the consumer adds what it gave back to the
    order's refunded total, and the order becomes refunded.

    Given an order of "900.00" GBP awaiting payment
    And a card payment of "100.00" GBP captured for that order
    And the lender advances "800.00" GBP for that order
    And the allocation confirms the advance and the order is marked paid
    And the collected order state is "paid"
    And a refund of "100.00" GBP is requested against that payment
    And the gateway pays the refund out
    And the allocation confirms the reversal
    And the collected order state is "partially_refunded"
    When "800.00" GBP of the advance is refunded to the lender
    And the allocation confirms the reversal
    Then the order's allocation has "900.00" GBP remaining
    And the collected order state is "refunded"
