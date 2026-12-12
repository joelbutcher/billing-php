Feature: Refund lifecycle
  A Refund is the outbound sibling of a Payment: requested, submitted to the
  gateway, then succeeded or failed. Every refund is linked to its originating
  payment and charge transaction; only success produces a financial fact.

  A refund can also settle onto the customer's stored balance instead of going
  back out through the gateway. That route instructs no provider, so it settles
  straight from requested, and it reverses income against a liability to the
  customer rather than against gateway clearing. Both routes go through this
  aggregate, so both are bounded by the one cumulative cap.

  A refund can name the order line it reverses, so a single-item return out of a
  multi-line basket says which item it undoes. One refund is one amount, so a
  return of two items is two refunds.

  Nothing here bounds a refund in time. Card schemes stop taking refunds after
  their own window, and the gateway is the only authority on its own window: a
  time-barred refund comes back as a failure carrying the provider's own code,
  and the money goes out onto stored balance instead.

  Scenario: A full refund succeeds and posts its contra entry
    Given a captured charge of "42.00" GBP from payment "pay-1" via "stripe"
    When a refund of "42.00" GBP is requested and the gateway confirms it
    Then the refund state is "succeeded"
    And the refund yields a "refund" transaction of "42.00" GBP linked to the originating charge
    And recording the refund in the ledger debits "refunds" and credits "gateway_clearing:stripe" with "42.00" GBP

  Scenario: A partial refund leaves the original charge untouched
    Given a captured charge of "100.00" GBP from payment "pay-1" via "stripe"
    When a refund of "30.00" GBP is requested and the gateway confirms it
    Then the refund state is "succeeded"
    And the refund yields a "refund" transaction of "30.00" GBP linked to the originating charge

  Scenario: A failed refund produces no financial facts
    Given a captured charge of "42.00" GBP from payment "pay-1" via "stripe"
    When a refund of "42.00" GBP is requested and the gateway rejects it with code "refund_rejected"
    Then the refund state is "failed"
    And the refund yields no transaction

  Scenario: A provider's refund outcome is recorded through its commands
    Given a captured charge of "42.00" GBP from payment "pay-1" via "stripe"
    When a refund of "42.00" GBP is requested and its submission and success are handled as commands
    Then the refund state is "succeeded"
    And the refund yields a "refund" transaction of "42.00" GBP linked to the originating charge

  Scenario: A provider's refund failure is recorded through its command
    Given a captured charge of "42.00" GBP from payment "pay-1" via "stripe"
    When a refund of "42.00" GBP is requested and its submission and failure with code "refund_rejected" are handled as commands
    Then the refund state is "failed"
    And the refund yields no transaction

  Scenario: Cumulative refunds cannot exceed the captured amount
    Given a captured charge of "100.00" GBP from payment "pay-1" via "stripe" already refunded "80.00" GBP
    When a refund of "30.00" GBP is requested
    Then the refund request is rejected as "exceeds_refundable"

  Scenario: A refund settled onto stored balance never reaches a gateway
    Given a captured charge of "42.00" GBP from payment "pay-1" via "stripe"
    When a refund of "12.00" GBP is requested onto the balance of customer "cust-1"
    Then the refund state is "succeeded"
    And the refund yields a "refund_to_balance" transaction of "12.00" GBP linked to the originating charge
    And recording the refund in the ledger debits "refunds" and credits "customer_balance:internal" with "12.00" GBP

  Scenario: The cumulative cap cannot be walked around by routing to stored balance
    Given a captured charge of "100.00" GBP from payment "pay-1" via "stripe" already refunded "80.00" GBP
    When a refund of "30.00" GBP is requested onto the balance of customer "cust-1"
    Then the refund request is rejected as "exceeds_refundable"

  Scenario: A single-item return says which line it reverses
    Given a captured charge of "100.00" GBP from payment "pay-1" via "stripe"
    When a refund of "30.00" GBP for line "line-2" is requested and the gateway confirms it
    Then the refund state is "succeeded"
    And the refund records that it reverses line "line-2"

  Scenario: A refund against the charge as a whole names no line
    Given a captured charge of "100.00" GBP from payment "pay-1" via "stripe"
    When a refund of "30.00" GBP is requested and the gateway confirms it
    Then the refund records that it reverses no particular line

  Scenario: A refund the scheme will no longer take goes out as stored credit instead
    Given a captured charge of "42.00" GBP from payment "pay-1" via "stripe"
    When a refund of "42.00" GBP is requested and the gateway rejects it with code "refund_window_expired"
    Then the refund state is "failed"
    And the refund yields no transaction
    When a refund of "42.00" GBP is requested onto the balance of customer "cust-1"
    Then the refund state is "succeeded"
    And the refund yields a "refund_to_balance" transaction of "42.00" GBP linked to the originating charge
