Feature: Metered API usage, billed afterwards or paid from prepaid credit
  A customer pays for an API by how much they use it. Usage is counted, cleaned of
  duplicates and priced outside the core. It reaches the core as one charge per
  customer for each billing window: either a usage invoice sent afterwards, or a
  deduction from credit the customer bought in advance, in packs. The core never
  sees single requests.

  Scenarios tagged @gap describe behaviour the core doesn't have yet. The default run
  leaves them out, `composer test:gaps` runs them, and each fails until it is built.
  Where a step has to use the nearest thing the core offers today, its definition
  says so.

  Scenario: Usage priced per thousand tokens is billed at a whole-penny rate
    Pricing per thousand tokens gives a rate that is a whole number of pennies, so
    the invoice can show both the quantity and the rate.

    Given a usage invoice for the API customer
    When 1500 "thousand tokens" at "0.02" GBP each are billed on it
    And the usage invoice is issued
    Then the usage invoice comes to "30.00" GBP

  Scenario: Usage inside the free allowance is billed at nothing
    Given a usage invoice for the API customer
    When 1000 "free requests" at "0.00" GBP each are billed on it
    And the usage invoice is issued
    Then the usage invoice comes to "0.00" GBP

  @gap
  Scenario: An expiring pack can use up its own card money and leave the promotional credit
    Credit expiry is the business's own policy. Here a credit pack the customer
    paid for by card expires unused, and the business decides the expiry uses up the
    pack's card money, not the promotional credit. The core can't take that choice
    yet. A deduction gives only an amount and the balance picks which money it takes,
    so it takes the promotional credit. That leaves expired card money that can still
    be paid back to the card. The fix being considered lets a deduction say which
    money it takes, up to what each holds.

    Given the API customer bought a "100.00" GBP credit pack by card
    And the API customer was given "20.00" GBP of promotional credit
    When the business expires the unused "100.00" GBP credit pack, using up the pack's card money
    Then the API customer holds "20.00" GBP of credit
    And paying "20.00" GBP back to the card that bought the pack is refused, as more than the pack has left

  @gap
  Scenario: Crediting back a usage window where every request failed gives back the card money it used
    A usage window was paid from the pack, then corrected to nothing because every
    request in it failed. The customer is back where they started, so the whole pack
    can still go back to their card. The core can't reverse a deduction yet. The
    nearest thing is a credit note, which comes back as new credit rather than as the
    card money the window used, so the pack can no longer be paid back in full. The
    fix being considered reverses a deduction and restores the money it took.

    Given the API customer bought a "20.00" GBP credit pack by card
    And usage window "win-1" is paid "5.00" GBP from the API customer's credit
    When usage window "win-1" is credited back in full
    Then the API customer holds "20.00" GBP of credit
    And paying "20.00" GBP back to the card that bought the pack is accepted
