Feature: Customer balance credit-on-account
  Credit-on-account is held as money, scoped by currency, and never goes
  negative: what a customer owes is recorded apart from it, as chargeback
  debt or as a claim to settle an order's receivable. Internal credit and the gateway-held
  mirror are separate compartments. It emits billing.balance.* facts; the order
  settlement saga draws on the balance before any gateway is asked — this
  feature exercises the aggregate directly.

  A credit says why it exists, and a credit that settles a refund names the
  refund. The cumulative-refund cap lives on the Refund aggregate, so a refund
  credit pointing at nothing would be money handed back that passed no cap.

  Scenario: A credit raises the internal balance
    Given a customer with no balance
    When "20.00" GBP is credited as "goodwill"
    Then the internal GBP balance is "20.00" GBP
    And a "billing.balance.credited" fact is emitted

  Scenario: Applying balance to an order draws from internal credit
    Given a customer with a "50.00" GBP internal balance
    When "30.00" GBP is applied to order "order-1"
    Then the internal GBP balance is "20.00" GBP
    And a "billing.balance.applied_to_order" fact for "30.00" GBP is emitted

  Scenario: Applying more than the balance is refused rather than capped
    Given a customer with a "20.00" GBP internal balance
    When "30.00" GBP is applied to order "order-1"
    Then applying is rejected as "insufficient_balance"
    And the internal GBP balance is "20.00" GBP

  Scenario: A redelivered usage payment is applied to the order once
    Messages arrive at least once. Naming the application makes the second
    delivery apply nothing, and answers with what was first applied.

    Given a customer with a "50.00" GBP internal balance
    When "30.00" GBP is applied to order "order-1" as application "usage-evt-1"
    And "30.00" GBP is applied to order "order-1" as application "usage-evt-1"
    Then the internal GBP balance is "20.00" GBP
    And order "order-1" received 1 balance application

  Scenario: Two applications to one order are both applied
    One order can be funded by several applications, each under its own name.

    Given a customer with a "50.00" GBP internal balance
    When "30.00" GBP is applied to order "order-1" as application "draw-1"
    And "15.00" GBP is applied to order "order-1" as application "draw-2"
    Then the internal GBP balance is "5.00" GBP
    And order "order-1" received 2 balance applications

  Scenario: A charge from your own billing system is settled from the balance once
    Usage events arrive at least once. Naming the charge makes the second
    delivery take nothing.

    Given a customer with a "20.00" GBP internal balance
    When "4.00" GBP is debited for the charge "chg-1"
    And "4.00" GBP is debited for the charge "chg-1"
    Then the internal GBP balance is "16.00" GBP
    And the charge "chg-1" is debited exactly once

  Scenario: Debiting a charge for more than the balance is refused rather than capped
    Given a customer with a "3.00" GBP internal balance
    When "4.00" GBP is debited for the charge "chg-1"
    Then debiting the charge is rejected as "insufficient_balance"
    And the internal GBP balance is "3.00" GBP

  Scenario: Sub-balances are currency-scoped
    Given a customer with a "20.00" GBP internal balance
    When "15.00" EUR is credited as "overpayment"
    Then the internal GBP balance is "20.00" GBP
    And the internal EUR balance is "15.00" EUR

  Scenario: Refund-to-balance credits without touching a gateway
    Given a customer with no balance
    When "12.00" GBP is credited as the refund "ref-1"
    Then the internal GBP balance is "12.00" GBP
    And a "billing.balance.credited" fact is emitted
    And that credit names the refund "ref-1"

  Scenario: A refund credit cannot be raised without a refund to point at
    Given a customer with no balance
    When "12.00" GBP is credited as a refund naming nothing
    Then raising the credit is refused as a programmer error
    And the internal GBP balance is "0.00" GBP

  Scenario: A top-up capture delivered twice is credited once
    Webhooks arrive at least once. A top-up names the gateway event that
    captured it, so the same capture arriving again credits nothing more.

    Given a customer with no balance
    When "20.00" GBP is credited for the top-up payment "payment-1" captured by gateway event "evt_capture_1"
    And "20.00" GBP is credited for the top-up payment "payment-1" captured by gateway event "evt_capture_1"
    Then the internal GBP balance is "20.00" GBP

  Scenario: A second capture on the same top-up payment is credited
    Given a customer with no balance
    When "20.00" GBP is credited for the top-up payment "payment-1" captured by gateway event "evt_capture_1"
    And "5.00" GBP is credited for the top-up payment "payment-1" captured by gateway event "evt_capture_2"
    Then the internal GBP balance is "25.00" GBP

  Scenario: A gateway-held mirror ingests an auto-application without commanding the gateway
    Given a customer with a gateway-held mirror of "40.00" GBP
    When the gateway reports it auto-applied "25.00" GBP to an invoice
    Then a "billing.balance.gateway_application_ingested" fact for "25.00" GBP is emitted
    And the mirrored GBP balance is "15.00" GBP

  Scenario: Reconciliation detects a mirror divergence
    Given a customer with a gateway-held mirror of "40.00" GBP
    When reconciliation fetches a gateway balance of "35.00" GBP
    Then a "billing.balance.mirror_discrepancy_detected" fact is emitted

  Scenario: Unused balance is reserved, then paid back once the gateway confirms the refund
    Given a customer who topped up "20.00" GBP by card
    When "16.00" GBP of it is withdrawn back to the card that topped it up with "20.00" GBP
    Then the internal GBP balance is "4.00" GBP
    When the gateway accepts the refund for the withdrawal
    And the gateway confirms the refund for the withdrawal
    Then a "billing.balance.withdrawal_paid" fact is emitted
    And the withdrawal produces a "balance_payout" of "16.00" GBP
    And the internal GBP balance is "4.00" GBP

  Scenario: Withdrawing more than the balance is refused rather than capped
    Given a customer who topped up "20.00" GBP by card
    And "10.00" GBP is applied to order "order-1"
    When "16.00" GBP of it is withdrawn back to the card that topped it up with "20.00" GBP
    Then the withdrawal is refused as "insufficient_balance"
    And the internal GBP balance is "10.00" GBP

  Scenario: Withdrawing more than the top-up can still refund is refused
    The card can only take back what it paid in, less what has already been
    refunded to it.

    Given a customer who topped up "30.00" GBP by card
    And "10.00" GBP of that top-up was already refunded to the card
    When "25.00" GBP of it is withdrawn back to the card that topped it up with "30.00" GBP
    Then the withdrawal is refused as "exceeds_refundable"
    And the internal GBP balance is "30.00" GBP

  Scenario: Goodwill cannot be paid out to a card as cash
    A withdrawal returns the cash a card paid in. Goodwill was never cash, so
    it stays on the balance to spend, however much the card could still take
    back.

    Given a customer who topped up "20.00" GBP by card
    And "80.00" GBP is credited as "goodwill"
    When "50.00" GBP of it is withdrawn back to the card that topped it up with "100.00" GBP
    Then the withdrawal is refused as "exceeds_top_up"
    And the internal GBP balance is "100.00" GBP

  Scenario: Cash already spent cannot be withdrawn once goodwill takes its place
    Given a customer who topped up "100.00" GBP by card
    And "80.00" GBP is applied to order "order-1"
    And "80.00" GBP is credited as "goodwill"
    When "100.00" GBP of it is withdrawn back to the card that topped it up with "100.00" GBP
    Then the withdrawal is refused as "exceeds_top_up"
    And the internal GBP balance is "100.00" GBP

  Scenario: A withdrawal cannot refund a charge that did not top up this balance
    Refunding another customer's charge would pay this balance out to their
    card.

    Given a customer who topped up "20.00" GBP by card
    When "10.00" GBP of it is withdrawn back to the card behind charge "ch_another_customer", which captured "50.00" GBP
    Then the withdrawal is refused as "charge_not_a_top_up"
    And the internal GBP balance is "20.00" GBP

  Scenario: A top-up that named no charge cannot be withdrawn
    Given a customer whose top-up of "20.00" GBP named no charge
    When "10.00" GBP of it is withdrawn back to the card that topped it up with "20.00" GBP
    Then the withdrawal is refused as "charge_not_a_top_up"
    And the internal GBP balance is "20.00" GBP

  Scenario: A declined refund puts the reserved money back and posts nothing
    Given a customer who topped up "20.00" GBP by card
    When "16.00" GBP of it is withdrawn back to the card that topped it up with "20.00" GBP
    And the gateway declines the refund for the withdrawal
    Then a "billing.balance.withdrawal_failed" fact is emitted
    And the internal GBP balance is "20.00" GBP
    And the withdrawal produces no payout
