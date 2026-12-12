Feature: Metered API usage billed from rated windows and prepaid credit
  A customer calls a metered API. Usage is counted, de-duplicated and rated
  outside the core, then reaches it as one charge per customer per window: a
  usage invoice in arrears, or a debit from prepaid credit the customer bought
  in packs. The core never sees single requests.

  A scenario tagged @gap describes behaviour the core does not have yet. The
  default run leaves those out; `composer test:gaps` runs them, and each fails
  until the behaviour it describes is built. Where a step has to reach for the
  nearest operation the core offers today, its definition says so.

  Scenario: Usage rated per thousand tokens is billed at a whole-penny rate
    Choosing a billing unit whose price is a whole number of pennies keeps the
    line's quantity and rate on the invoice.

    Given a usage invoice for the API customer
    When 1234 units of "thousand tokens" at "0.02" GBP each are billed on it
    And the usage invoice is placed
    Then the usage invoice asks for "24.68" GBP

  Scenario: Usage inside the free allowance is billed at nothing
    Given a usage invoice for the API customer
    When 1000 units of "free requests" at "0.00" GBP each are billed on it
    And the usage invoice is placed
    Then the usage invoice asks for "0.00" GBP

  @gap
  Scenario: A debit draws on the funds the consumer chooses, so an expired pack leaves promotional credit to spend
    Expiry is the consumer's policy: here a credit pack the customer paid for
    expires unused, and the consumer decides the expiry draws on that pack's
    own card money, not on the promotional credit. The core has no way to
    accept that choice yet. A debit takes an amount alone and the balance
    picks which funds it draws on, so the expiry is drawn from the promotional
    credit and leaves expired card money that can still be paid back. A
    proposed debit names the funds it draws on, within what each holds.

    Given the API customer bought a "100.00" GBP credit pack by card
    And the API customer was given "20.00" GBP of promotional credit
    When the consumer expires the unused "100.00" GBP credit pack, drawing on the pack's card money
    Then the API customer holds "20.00" GBP of credit
    And paying "20.00" GBP back to the card that bought the pack is refused as "exceeds_top_up"

  @gap
  Scenario: Crediting back a failed request window gives back the card money it drew
    A window debited from the pack is corrected to nothing, because every
    request in it failed. The customer is back where they started, so the whole
    pack can still go back to their card. The core has no reversal of a debit
    yet: the nearest is a credit note, which comes back as new credit rather
    than as the card money the debit drew, so the pack can no longer be paid
    back in full. A proposed reversal of a debit restores the funds it drew.

    Given the API customer bought a "20.00" GBP credit pack by card
    And usage window "win-1" is debited "5.00" GBP from the API customer's credit
    When usage window "win-1" is credited back in full
    Then the API customer holds "20.00" GBP of credit
    And paying "20.00" GBP back to the card that bought the pack is accepted
