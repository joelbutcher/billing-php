Feature: Customer balance
  A customer balance is credit a customer holds with the merchant, to spend on
  later orders. It is kept separately for each currency and never goes below
  zero. Money the customer owes the merchant, such as a chargeback they still
  have to repay, is tracked separately, never as a negative balance. These
  scenarios work on the balance directly. Spending it at checkout, before any
  card is charged, is covered in process.feature.

  Some payment providers hold a balance of their own for the customer. The
  merchant keeps a copy of it to check against, apart from the credit it holds
  itself.

  Every credit says why it was given. A credit that pays out a refund must name
  that refund, because the refund is what stops a customer being refunded more
  than they paid.

  Scenario: Crediting a customer adds to their balance
    Given a customer with no balance
    When "20.00" GBP is credited as "goodwill"
    Then the customer has "20.00" GBP of credit to spend
    And the credit is recorded

  Scenario: Spending credit on an order takes it off the balance
    Given a customer with "50.00" GBP of credit
    When "30.00" GBP of credit is spent on order "order-1"
    Then the customer has "20.00" GBP of credit to spend
    And the balance records "30.00" GBP spent on the order

  Scenario: Spending more credit than the customer has is refused, not cut down to what they have
    Given a customer with "20.00" GBP of credit
    When "30.00" GBP of credit is spent on order "order-1"
    Then spending the credit is refused as "insufficient_balance"
    And the customer has "20.00" GBP of credit to spend

  Scenario: A request to spend credit that arrives twice is only spent once
    Messages can arrive more than once. Each request to spend credit carries its
    own name, so a repeat spends nothing and gets the first answer back.

    Given a customer with "50.00" GBP of credit
    When "30.00" GBP of credit is spent on order "order-1" by request "usage-evt-1"
    And "30.00" GBP of credit is spent on order "order-1" by request "usage-evt-1"
    Then the customer has "20.00" GBP of credit to spend
    And order "order-1" was paid from the balance 1 time

  Scenario: Two different requests to spend credit on one order are both spent
    Given a customer with "50.00" GBP of credit
    When "30.00" GBP of credit is spent on order "order-1" by request "draw-1"
    And "15.00" GBP of credit is spent on order "order-1" by request "draw-2"
    Then the customer has "5.00" GBP of credit to spend
    And order "order-1" was paid from the balance 2 times

  Scenario: A charge from the merchant's own billing is taken from the balance once
    The merchant's own system can raise a charge, for usage say, and settle it
    from the balance. The charge can arrive more than once, and only the first
    takes anything.

    Given a customer with "20.00" GBP of credit
    When "4.00" GBP is taken from the balance for charge "chg-1"
    And "4.00" GBP is taken from the balance for charge "chg-1"
    Then the customer has "16.00" GBP of credit to spend
    And charge "chg-1" was taken from the balance only once

  Scenario: A charge for more than the balance is refused, not cut down to what is there
    Given a customer with "3.00" GBP of credit
    When "4.00" GBP is taken from the balance for charge "chg-1"
    Then taking the charge from the balance is refused as "insufficient_balance"
    And the customer has "3.00" GBP of credit to spend

  Scenario: Credit in each currency is kept separately
    Given a customer with "20.00" GBP of credit
    When "15.00" EUR is credited as "overpayment"
    Then the customer has "20.00" GBP of credit to spend
    And the customer has "15.00" EUR of credit to spend

  Scenario: A refund can be paid onto the balance without going through a provider
    Given a customer with no balance
    When "12.00" GBP is credited for refund "ref-1"
    Then the customer has "12.00" GBP of credit to spend
    And the credit is recorded
    And the credit names refund "ref-1"

  Scenario: A refund credit must say which refund it is for
    Given a customer with no balance
    When "12.00" GBP is credited for a refund without saying which one
    Then the credit is refused as a programming mistake
    And the customer has "0.00" GBP of credit to spend

  Scenario: A top-up reported twice is credited once
    A top-up is the customer paying money onto their balance. The provider
    reports each capture of the payment in an event, and the same event
    can be delivered twice.

    Given a customer with no balance
    When top-up payment "payment-1" is captured for "20.00" GBP in provider event "evt_capture_1"
    And top-up payment "payment-1" is captured for "20.00" GBP in provider event "evt_capture_1"
    Then the customer has "20.00" GBP of credit to spend

  Scenario: A second capture on the same top-up is credited as well
    Given a customer with no balance
    When top-up payment "payment-1" is captured for "20.00" GBP in provider event "evt_capture_1"
    And top-up payment "payment-1" is captured for "5.00" GBP in provider event "evt_capture_2"
    Then the customer has "25.00" GBP of credit to spend

  Scenario: The merchant's copy follows when the provider spends its balance on an invoice
    The provider did this on its own, so the merchant only records it and asks
    the provider to do nothing.

    Given a customer whose payment provider holds "40.00" GBP of credit for them
    When the provider reports it used "25.00" GBP of that credit on an invoice
    Then the balance records the provider using "25.00" GBP
    And the merchant's copy of the provider's balance shows "15.00" GBP

  Scenario: A check that finds the provider's balance has drifted reports the difference
    Given a customer whose payment provider holds "40.00" GBP of credit for them
    When a check finds the provider now holds "35.00" GBP
    Then the difference from the merchant's copy is reported

  Scenario: Unused credit is set aside, then paid back once the provider confirms the refund
    A withdrawal pays credit back to the card that topped up the balance. The
    money comes off the balance straight away and is paid out once the provider
    confirms it has refunded the card.

    Given a customer who topped up "20.00" GBP by card
    When the customer withdraws "16.00" GBP back to the card, whose top-up charge took "20.00" GBP
    Then the customer has "4.00" GBP of credit to spend
    When the provider accepts the refund for the withdrawal
    And the provider confirms it has paid the refund for the withdrawal
    Then the withdrawal is recorded as paid
    And the withdrawal is booked as a "balance_payout" of "16.00" GBP
    And the customer has "4.00" GBP of credit to spend

  Scenario: Withdrawing more than the balance is refused, not cut down to what is there
    Given a customer who topped up "20.00" GBP by card
    And "10.00" GBP of credit is spent on order "order-1"
    When the customer withdraws "16.00" GBP back to the card, whose top-up charge took "20.00" GBP
    Then the withdrawal is refused as "insufficient_balance"
    And the customer has "10.00" GBP of credit to spend

  Scenario: Withdrawing more than the card can still be refunded is refused
    A card can only take back what it paid, less what has already been
    refunded to it. Here that is 20.00.

    Given a customer who topped up "30.00" GBP by card
    And "10.00" GBP of that top-up has already been refunded to the card
    When the customer withdraws "25.00" GBP back to the card, whose top-up charge took "30.00" GBP
    Then the withdrawal is refused as "exceeds_refundable"
    And the customer has "30.00" GBP of credit to spend

  Scenario: Goodwill can't be paid out to a card as cash
    A withdrawal gives back cash the card paid in. Goodwill was never cash, so it
    stays on the balance to spend. That holds even when the card's charge was
    bigger and could take more back.

    Given a customer who topped up "20.00" GBP by card
    And "80.00" GBP is credited as "goodwill"
    When the customer withdraws "50.00" GBP back to the card, whose top-up charge took "100.00" GBP
    Then the withdrawal is refused as "exceeds_top_up"
    And the customer has "100.00" GBP of credit to spend

  Scenario: Top-up money that was spent can't be withdrawn, even after goodwill fills the balance back up
    Given a customer who topped up "100.00" GBP by card
    And "80.00" GBP of credit is spent on order "order-1"
    And "80.00" GBP is credited as "goodwill"
    When the customer withdraws "100.00" GBP back to the card, whose top-up charge took "100.00" GBP
    Then the withdrawal is refused as "exceeds_top_up"
    And the customer has "100.00" GBP of credit to spend

  Scenario: A withdrawal can't refund a charge that didn't top up this balance
    Refunding another customer's charge would pay this balance out to their
    card.

    Given a customer who topped up "20.00" GBP by card
    When the customer withdraws "10.00" GBP back to the card behind charge "ch_another_customer", which took "50.00" GBP
    Then the withdrawal is refused as "charge_not_a_top_up"
    And the customer has "20.00" GBP of credit to spend

  Scenario: A top-up that didn't say which charge paid for it can't be withdrawn
    Given a customer whose top-up of "20.00" GBP didn't say which charge paid for it
    When the customer withdraws "10.00" GBP back to the card, whose top-up charge took "20.00" GBP
    Then the withdrawal is refused as "charge_not_a_top_up"
    And the customer has "20.00" GBP of credit to spend

  Scenario: A declined refund puts the money back on the balance and books nothing
    Given a customer who topped up "20.00" GBP by card
    When the customer withdraws "16.00" GBP back to the card, whose top-up charge took "20.00" GBP
    And the provider declines the refund for the withdrawal
    Then the withdrawal is recorded as failed
    And the customer has "20.00" GBP of credit to spend
    And nothing is booked for the withdrawal
