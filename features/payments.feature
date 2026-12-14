Feature: Payments
  A payment is one attempt to take money from a customer. It can fail, wait for
  the customer, or succeed. If it fails, the customer tries again with a new
  attempt, and the failed one stays on record as it was.

  Once money has really moved, the payment produces a transaction: a permanent
  record of that money, which the books are built from. A transaction never
  changes afterwards.

  There are three ways to pay here. An immediate card payment takes the money
  straight away. An authorised card payment first puts a hold on the money and
  takes it later, which is called capturing. A direct debit collects from the
  payer's bank account and is only confirmed some days after it is sent.

  Scenario: An immediate card payment is captured and posted to the books
    Given an immediate card payment of "50.00" GBP is started through "stripe"
    When the gateway confirms it captured "50.00" GBP
    Then the payment is "captured"
    And this produces a "charge" of "50.00" GBP, traced back to the payment
    And posting the charge debits "50.00" GBP to "gateway_clearing:stripe" and credits it to "accounts_receivable"

  Scenario: A card that needs a security check waits for the payer before it is captured
    Given an immediate card payment of "50.00" GBP is started through "stripe"
    When the gateway asks the payer to confirm the payment with their bank
    Then the payment is "requires action"
    When the gateway confirms it captured "50.00" GBP
    Then the payment is "captured"

  Scenario: The same notification arriving twice changes nothing the second time
    Given an immediate card payment of "50.00" GBP is started through "stripe"
    When the gateway confirms it captured "50.00" GBP in notification "evt-1"
    And notification "evt-1" arrives again
    Then the payment is "captured"
    And nothing more was recorded the second time

  Scenario: A declined card is recorded, and trying again is a new attempt
    Given an immediate card payment of "50.00" GBP is started through "stripe"
    When the card is declined with code "card_declined"
    Then the payment is "failed"
    And the failure is recorded with the code "card_declined"
    When the customer tries again and the new attempt captures "50.00" GBP
    Then there have been 2 separate payment attempts
    And the latest attempt is "captured"

  Scenario: A hold that stays open after a partial capture can be captured twice
    Given a card payment of "100.00" GBP is authorised through "adyen", and the hold stays open after a partial capture
    When the gateway confirms it captured "60.00" GBP
    And the gateway confirms it captured "40.00" GBP
    Then the payment is "captured"
    And the captured total is "100.00" GBP

  Scenario: A partial capture that releases the hold leaves nothing more to capture
    This is the usual case. Whether the rest of the hold stays open is up to the
    card acquirer, the card scheme and the type of business. The code that talks
    to the provider records it on the authorisation. It is never guessed from the
    provider's name.

    Given a card payment of "100.00" GBP is authorised through "adyen"
    When the gateway confirms it captured "60.00" GBP
    Then the payment is "captured"
    And a further capture of "40.00" GBP is refused because the hold was released
    And the captured total is "60.00" GBP

  Scenario: An allowance lets a tip be captured on top of the hold
    Given a card payment of "100.00" GBP is authorised through "adyen", with room to capture "15.00" GBP more
    When the gateway confirms it captured "115.00" GBP
    Then the payment is "captured"
    And the captured total is "115.00" GBP

  Scenario: A hold can be raised before it is captured
    Hotels, car hire and fuel stations authorise an estimate and raise it later.
    The increase says how much to add, not the new total.

    Given a card payment of "100.00" GBP is authorised through "adyen"
    When the authorisation is raised by "50.00" GBP
    And the gateway confirms it captured "150.00" GBP
    Then the payment is "captured"
    And the captured total is "150.00" GBP

  Scenario: Releasing the rest of a hold keeps what was already captured
    This is what makes it different from cancelling the authorisation. The 40.00
    goes straight back to the cardholder to spend, instead of being held until
    the authorisation runs out. The payment stays captured with its 60.00.

    Given a card payment of "100.00" GBP is authorised through "adyen", and the hold stays open after a partial capture
    When the gateway confirms it captured "60.00" GBP
    And the remaining "40.00" GBP of the hold is released
    Then the payment is "captured"
    And the captured total is "60.00" GBP

  Scenario: An authorisation can be cancelled
    Given a card payment of "100.00" GBP is authorised through "adyen"
    When the authorisation is cancelled
    Then the payment is "voided"

  Scenario: An authorisation that is never captured runs out
    Given a card payment of "100.00" GBP is authorised through "adyen"
    When the authorisation runs out unused
    Then the payment is "authorization expired"

  Scenario: A direct debit is confirmed days after it is sent
    Given a direct debit of "10.00" GBP is sent to "gocardless"
    Then the payment is "submitted"
    When the bank confirms the money was collected
    Then the payment is "confirmed"
    And this produces a "charge" of "10.00" GBP, traced back to the payment

  Scenario: A direct debit can fail before it is confirmed
    Given a direct debit of "10.00" GBP is sent to "gocardless"
    When the collection fails with code "insufficient_funds"
    Then the payment is "failed"
    And no money was taken, so nothing is recorded

  Scenario: A claim after a direct debit is confirmed puts the payment in dispute
    Under the direct debit guarantee the payer can ask their bank for the money
    back, even after it was collected. This is called an indemnity claim.

    Given a direct debit of "10.00" GBP has been collected by "gocardless"
    When the payer's bank claims back "10.00" GBP
    Then the payment is "disputed"
    And this produces a "chargeback" of "10.00" GBP, traced back to the payment

  Scenario: Winning a dispute puts the payment back to confirmed
    Given a direct debit of "10.00" GBP has been collected by "gocardless"
    When the payer's bank claims back "10.00" GBP
    And the merchant wins the dispute
    Then the payment is "confirmed"

  Scenario: Losing a dispute ends the payment with the money gone
    Losing, or not contesting at all, is the more common ending. It has its own
    state, so an operator can tell it apart from a claim still being fought. If a
    dispute were never settled, the payment would stay disputed for ever.

    Given a direct debit of "10.00" GBP has been collected by "gocardless"
    When the payer's bank claims back "10.00" GBP
    And the merchant loses the dispute
    Then the payment is "dispute lost"
    And the settled total is still "10.00" GBP

  Scenario: A dispute that is taken further is simply a second claim
    A chargeback is when the cardholder's bank takes card money back. If the
    merchant wins, the bank can take the case further and take the money again.
    Winning gave back the whole amount, so the whole amount is at risk again. The
    core tracks the money at each stage, not the case itself, so this is just
    the next claim.

    Given an immediate card payment of "50.00" GBP is started through "stripe"
    When the gateway confirms it captured "50.00" GBP
    And the cardholder's bank raises a chargeback of "50.00" GBP
    And the merchant wins the dispute
    Then the payment is "captured"
    When the cardholder's bank raises a chargeback of "50.00" GBP
    Then the payment is "disputed"
    When the merchant loses the dispute
    Then the payment is "dispute lost"

  Scenario: The dispute fee is recorded against the payment in its own account
    The fee is a cost, not a step in the dispute, so the claim stays open. It goes
    to its own expense account, never mixed with processing costs. A business
    that can't see what disputes cost it can't tell whether fighting them is
    worth it.

    Given a direct debit of "10.00" GBP has been collected by "gocardless"
    When the payer's bank claims back "10.00" GBP
    And a dispute fee of "15.00" GBP is charged
    Then the payment is "disputed"
    And this produces a "dispute fee" of "15.00" GBP, traced back to the payment
    And posting the dispute fee debits "15.00" GBP to "dispute_fees:gocardless" and credits it to "gateway_clearing:gocardless"

  Scenario: The dispute fee is charged even when the dispute is lost
    Given a direct debit of "10.00" GBP has been collected by "gocardless"
    When the payer's bank claims back "10.00" GBP
    And the merchant loses the dispute
    And a dispute fee of "15.00" GBP is charged
    Then the payment is "dispute lost"
    And this produces a "dispute fee" of "15.00" GBP, traced back to the payment

  Scenario: A renewal tells the card scheme the merchant started it and which payment it follows
    The card network gives a customer's first payment a reference. Later charges
    on the saved card quote it. Without it a renewal looks like a new checkout,
    and the card scheme declines it or makes the merchant liable for fraud.

    Given a renewal payment of "12.00" GBP through "stripe" that follows network reference "ntid-1"
    When the renewal is sent to the gateway
    Then the gateway was told the charge was started by the "merchant" and follows "ntid-1"
    When the gateway confirms it captured "12.00" GBP
    Then the payment is "captured"

  Scenario: A renewal without saved card details can't be started
    Given a renewal payment of "12.00" GBP through "stripe" with no saved card details
    Then starting it is refused because a renewal needs saved card details

  Scenario: The first payment keeps the network reference that later charges quote
    Given an immediate card payment of "50.00" GBP is started through "stripe"
    When the gateway confirms it captured "50.00" GBP
    And the card network gives the payment the reference "ntid-1"
    Then the payment keeps network reference "ntid-1"

  Scenario: A payment keeps only a reference to the direct debit mandate
    A mandate is the payer's permission for a merchant to collect by direct
    debit. The provider holds it. The payment keeps only its reference.

    Given a direct debit of "10.00" GBP is sent to "gocardless"
    When the "gocardless" mandate "md-123" is attached to the payment
    Then the payment is linked to mandate "md-123"
    When the mandate is revoked
    Then the payment is linked to no mandate
