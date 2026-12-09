Feature: Payment attempt lifecycle
  A Payment is a fallible attempt with a lifecycle; a Transaction is the
  immutable confirmed fact the Ledger consumes. Attempts fail and retry as
  distinct aggregates; facts never change. Declines are values, never
  exceptions; one payment stream never mixes providers.

  Scenario: An instant charge captures and posts its Charge transaction
    Given an instant payment of "42.00" GBP initiated with "stripe"
    When the gateway confirms capture of "42.00" GBP via event "evt-1"
    Then the payment state is "captured"
    And the captured event yields a "charge" transaction of "42.00" GBP provenanced to the payment
    And recording it in the ledger debits "gateway_clearing:stripe" and credits "accounts_receivable" with "42.00" GBP

  Scenario: A 3DS challenge defers capture until the payer acts
    Given an instant payment of "42.00" GBP initiated with "stripe"
    When the gateway requires payer action
    Then the payment state is "requires_action"
    When the gateway confirms capture of "42.00" GBP via event "evt-1"
    Then the payment state is "captured"

  Scenario: A duplicated confirmation webhook changes nothing twice
    Given an instant payment of "42.00" GBP initiated with "stripe"
    When the gateway confirms capture of "42.00" GBP via event "evt-1"
    And the same capture webhook "evt-1" is delivered again
    Then the payment state is "captured"
    And no additional payment events were recorded by the replay

  Scenario: A decline is a value and the retry is a distinct new attempt
    Given an instant payment of "42.00" GBP initiated with "stripe"
    When the gateway declines the charge with code "card_declined"
    Then the payment state is "failed"
    And the recorded failure carries the code "card_declined"
    When a fresh attempt for "42.00" GBP captures via event "evt-2"
    Then there are 2 distinct payment attempts
    And the latest attempt's state is "captured"

  Scenario: An authorization whose hold survives a partial capture is drawn on twice
    Given an authorized payment of "100.00" GBP with "adyen" whose hold survives partial capture
    When the gateway confirms capture of "60.00" GBP via event "evt-1"
    And the gateway confirms capture of "40.00" GBP via event "evt-2"
    Then the payment state is "captured"
    And the captured total is "100.00" GBP

  Scenario: A partial capture that releases the hold leaves nothing to draw on
    # This is the more common programme. Whether the residual hold survives belongs to the acquirer, the
    # scheme and the MCC, so it is recorded on the authorization by the adapter that knows -- never
    # inferred from a provider name.
    Given an authorized payment of "100.00" GBP with "adyen"
    When the gateway confirms capture of "60.00" GBP via event "evt-1"
    Then the payment state is "captured"
    And a further capture of "40.00" GBP is refused because the hold was released
    And the captured total is "60.00" GBP

  Scenario: An overcapture allowance lets a gratuity be captured above the hold
    Given an authorized payment of "100.00" GBP with "adyen" with an overcapture allowance of "15.00" GBP
    When the gateway confirms capture of "115.00" GBP via event "evt-1"
    Then the payment state is "captured"
    And the captured total is "115.00" GBP

  Scenario: An estimate is incremented before it is drawn on
    # Hotels, car hire and fuel authorize an estimate and grow it. Additive, so the
    # instruction names what to add rather than a new total.
    Given an authorized payment of "100.00" GBP with "adyen"
    When the authorization is incremented by "50.00" GBP
    And the gateway confirms capture of "150.00" GBP via event "evt-1"
    Then the payment state is "captured"
    And the captured total is "150.00" GBP

  Scenario: A partial reversal releases the residual without ending the attempt
    Given an authorized payment of "100.00" GBP with "adyen" whose hold survives partial capture
    When the gateway confirms capture of "60.00" GBP via event "evt-1"
    And the residual authorization of "40.00" GBP is reversed
    # This is what distinguishes it from a void: the 40.00 goes back to the cardholder's
    # available balance instead of sitting on it until the window lapses, and the attempt
    # stays exactly where it was with its 60.00 captured.
    Then the payment state is "captured"
    And the captured total is "60.00" GBP

  Scenario: An authorization can be voided
    Given an authorized payment of "100.00" GBP with "adyen"
    When the authorization is voided
    Then the payment state is "voided"

  Scenario: An unexercised authorization expires
    Given an authorized payment of "100.00" GBP with "adyen"
    When the authorization window lapses
    Then the payment state is "authorization_expired"

  Scenario: A direct debit confirms days after submission
    Given a direct-debit collection of "9.99" GBP submitted with "gocardless"
    Then the payment state is "submitted"
    When the scheme confirms the collection via event "evt-1"
    Then the payment state is "confirmed"
    And the confirmed event yields a "charge" transaction of "9.99" GBP provenanced to the payment

  Scenario: A direct debit fails before confirmation
    Given a direct-debit collection of "9.99" GBP submitted with "gocardless"
    When the scheme reports failure with code "insufficient_funds"
    Then the payment state is "failed"
    And no transaction can be produced from this attempt

  Scenario: A late failure after confirmation marks the payment disputed
    Given a confirmed direct-debit payment of "9.99" GBP with "gocardless"
    When an indemnity claim of "9.99" GBP arrives via event "evt-9"
    Then the payment state is "disputed"
    And the dispute yields a "chargeback" transaction of "9.99" GBP provenanced to the payment

  Scenario: A dispute won in the merchant's favour restores the settled state
    Given a confirmed direct-debit payment of "9.99" GBP with "gocardless"
    When an indemnity claim of "9.99" GBP arrives via event "evt-9"
    And the scheme decides the dispute was "won" via event "evt-10"
    Then the payment state is "confirmed"

  Scenario: A dispute lost or uncontested ends the attempt with the money gone
    Given a confirmed direct-debit payment of "9.99" GBP with "gocardless"
    When an indemnity claim of "9.99" GBP arrives via event "evt-9"
    And the scheme decides the dispute was "lost" via event "evt-10"
    # Terminal, and distinguishable from a claim still being fought. Losing or never
    # contesting is the more common ending; never resolving would leave the attempt
    # "disputed" forever and tell an operator nothing.
    Then the payment state is "dispute_lost"
    And the settled total is still "9.99" GBP

  Scenario: An escalated dispute is a second claim, not a second stage
    Given an instant payment of "42.00" GBP initiated with "stripe"
    When the gateway confirms capture of "42.00" GBP via event "evt-1"
    And a chargeback of "42.00" GBP arrives via event "evt-2"
    And the scheme decides the dispute was "won" via event "evt-3"
    Then the payment state is "captured"
    # The issuer escalates to pre-arbitration and takes the money again. Winning returned
    # the whole settled amount, so the whole settled amount is exposed again -- the core
    # models the money of each stage (the reversal, the return, the fee) and not the case
    # file, so an escalation is simply the next claim.
    When a chargeback of "42.00" GBP arrives via event "evt-4"
    Then the payment state is "disputed"
    When the scheme decides the dispute was "lost" via event "evt-5"
    Then the payment state is "dispute_lost"

  Scenario: The scheme's dispute fee keeps its provenance to the payment
    Given a confirmed direct-debit payment of "9.99" GBP with "gocardless"
    When an indemnity claim of "9.99" GBP arrives via event "evt-9"
    And the scheme charges a dispute fee of "15.00" GBP via event "evt-11"
    # A cost, not a step: the claim is still open.
    Then the payment state is "disputed"
    And the dispute fee yields a "dispute_fee" transaction of "15.00" GBP provenanced to the payment
    # Its own expense account, never pooled into processing cost -- a business that cannot see
    # its dispute cost separately cannot tell whether contesting is worth the effort.
    And recording it in the ledger debits "dispute_fees:gocardless" and credits "gateway_clearing:gocardless" with "15.00" GBP

  Scenario: The dispute fee is charged even when the dispute is lost
    Given a confirmed direct-debit payment of "9.99" GBP with "gocardless"
    When an indemnity claim of "9.99" GBP arrives via event "evt-9"
    And the scheme decides the dispute was "lost" via event "evt-10"
    And the scheme charges a dispute fee of "15.00" GBP via event "evt-11"
    Then the payment state is "dispute_lost"
    And the dispute fee yields a "dispute_fee" transaction of "15.00" GBP provenanced to the payment

  Scenario: A recurring charge tells the scheme it is merchant-initiated and what it chains to
    # Without this, a renewal would go out indistinguishable from a fresh checkout --
    # declined by the scheme, or accepted with the liability shift stripped.
    Given a recurring payment of "12.00" GBP with "stripe" chained to network transaction "ntid-1"
    When the recurring charge is sent to the gateway
    Then the gateway was told the charge is "merchant" initiated and chained to "ntid-1"
    When the gateway confirms capture of "12.00" GBP via event "evt-1"
    Then the payment state is "captured"

  Scenario: A recurring attempt with no stored credential cannot be opened at all
    Given a recurring payment of "12.00" GBP with "stripe" and no stored credential
    Then opening it is refused because a recurring attempt needs a stored credential

  Scenario: The initial transaction keeps the network reference later charges chain to
    Given an instant payment of "42.00" GBP initiated with "stripe"
    When the gateway confirms capture of "42.00" GBP via event "evt-1"
    And the scheme issues network transaction "ntid-1"
    Then the payment holds network transaction "ntid-1"

  Scenario: A mandate reference attaches and revokes as a token only
    Given a direct-debit collection of "9.99" GBP submitted with "gocardless"
    When mandate reference "md-123" from "gocardless" is attached
    Then the payment holds mandate reference "md-123"
    When the mandate is revoked
    Then the payment holds no mandate reference
