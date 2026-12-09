Feature: Marketplace splits, business invoicing, foreign currency and webhook resilience
  A platform sells goods for several sellers in one checkout. It collects as
  each seller's agent: the seller's share is owed onward, the platform keeps a
  commission, and tax is charged on that commission only, never on the
  seller's goods. Sellers are paid out later.

  The same core also invoices business customers on thirty-day terms: part
  payments, overpayments, one payment covering several invoices, bad debts and
  late-payment interest. Some customers are billed in EUR while the provider
  pays out in GBP. Providers redeliver webhooks, send them out of order, and
  sometimes fail mid-call.

  Scenarios tagged @gap describe what the core should do and does not do yet.

  # --- Marketplace -------------------------------------------------------

  Scenario: Each seller's order books its share onward, with tax on the commission only
    One checkout is modelled as one order per seller, each with its own
    placement. The seller's goods carry no tax here; the tax is the platform's
    own, on its commission.

    Given a marketplace on the agency chart
    And marketplace order "order-a" owes seller "seller_a" "54.00" GBP, with "5.00" GBP commission and "1.00" GBP VAT on the commission
    And marketplace order "order-b" owes seller "seller_b" "35.20" GBP, with "4.00" GBP commission and "0.80" GBP VAT on the commission
    Then the marketplace books show "principal_creditor:seller_a" at "-54.00" GBP
    And the marketplace books show "principal_creditor:seller_b" at "-35.20" GBP
    And the marketplace books show "commission_income:seller_a" at "-5.00" GBP
    And the marketplace books show "commission_income:seller_b" at "-4.00" GBP
    And the marketplace books show "tax_liability:VAT" at "-1.80" GBP
    And the marketplace books show "accounts_receivable" at "100.00" GBP

  Scenario: Refunding one seller's order leaves the other seller's share untouched
    Given a marketplace on the agency chart
    And marketplace order "order-a" owes seller "seller_a" "54.00" GBP, with "5.00" GBP commission and "1.00" GBP VAT on the commission
    And marketplace order "order-b" owes seller "seller_b" "35.20" GBP, with "4.00" GBP commission and "0.80" GBP VAT on the commission
    When the buyer is refunded "40.00" GBP of marketplace order "order-b", "0.80" GBP of it VAT
    Then the marketplace books show "principal_creditor:seller_b" at "0.00" GBP
    And the marketplace books show "commission_income:seller_b" at "0.00" GBP
    And the marketplace books show "principal_creditor:seller_a" at "-54.00" GBP
    And the marketplace books show "tax_liability:VAT" at "-1.00" GBP

  Scenario: A seller paid out later clears what the platform owed it
    Given a marketplace on the agency chart
    And marketplace order "order-a" owes seller "seller_a" "54.00" GBP, with "5.00" GBP commission and "1.00" GBP VAT on the commission
    When the platform pays seller "seller_a" "54.00" GBP on "2027-02-01"
    Then the marketplace books show "principal_creditor:seller_a" at "0.00" GBP
    And the marketplace books show "held_money_bank:default" at "-54.00" GBP

  Scenario: Replaying a seller's placement reproduces the same refund split
    The placement is rebuilt from its stored events alone, and the same
    refund handled again is recognised as a redelivery with the split it was
    first given. Nothing more reaches the books.

    Given a marketplace on the agency chart
    And marketplace order "order-a" owes seller "seller_a" "54.00" GBP, with "5.00" GBP commission and "1.00" GBP VAT on the commission
    And the buyer is refunded "30.00" GBP of marketplace order "order-a", "0.50" GBP of it VAT
    When the placement for marketplace order "order-a" is rebuilt from its stored events and the same refund is handled again
    Then the rebuilt placement reports a redelivery with the split it first recorded
    And the marketplace books show "principal_creditor:seller_a" at "-27.00" GBP

  @gap
  Scenario: Sellers sharing one order book their shares on separate placements
    One checkout total is one obligation, so the buyer's order holds every
    seller's lines. Each seller's share needs its own placement, so a refund
    of one seller's line gives back only that seller's share. The core has no
    placement per seller yet: a placement is keyed by its order alone, so the
    second seller's share has nowhere to go. A proposed placement id per order
    and principal, with its own stored prefix, leaves the existing
    `agency_placement:` ids as they are.

    Given a marketplace on the agency chart
    And marketplace order "order-1" owes seller "seller_a" "54.00" GBP, with "5.00" GBP commission and "1.00" GBP VAT on the commission
    When marketplace order "order-1" owes seller "seller_b" "35.20" GBP, with "4.00" GBP commission and "0.80" GBP VAT on the commission
    Then each seller in marketplace order "order-1" has its share booked on its own placement
    And the marketplace books show "principal_creditor:seller_b" at "-35.20" GBP

  @gap
  Scenario: A chargeback after the seller was paid is put on the seller when the consumer says so
    The scheme takes the buyer's money back after the platform has already
    paid the seller. Who bears that loss is the consumer's policy, set by its
    seller terms; here the consumer puts the seller's share on the seller,
    leaving the seller owing it to the platform until it is recovered. The
    core has no way to accept that allocation yet: a chargeback reverses no
    supply, so it cannot reverse the placement, and it posts to the
    platform's own chargebacks instead. A proposed recovery from the
    principal moves the amount the consumer names onto the principal's
    account.

    Given a marketplace on the agency chart
    And marketplace order "order-a" owes seller "seller_a" "54.00" GBP, with "5.00" GBP commission and "1.00" GBP VAT on the commission
    And the platform pays seller "seller_a" "54.00" GBP on "2027-02-01"
    When the buyer's card payment for marketplace order "order-a" is charged back for "60.00" GBP, the consumer putting "54.00" GBP of it on the seller
    Then the marketplace books show "principal_creditor:seller_a" at "54.00" GBP

  # --- Business invoicing on thirty-day terms --------------------------------

  Scenario: A part payment leaves the rest outstanding and an overpayment is reported exactly
    Given business invoice "inv-1" for "100.00" GBP is open
    When payment "pay-1" of "40.00" GBP is captured and pays "40.00" GBP towards business invoice "inv-1"
    Then business invoice "inv-1" has "60.00" GBP outstanding
    When payment "pay-2" of "70.00" GBP is captured and pays "70.00" GBP towards business invoice "inv-1"
    Then business invoice "inv-1" has "0.00" GBP outstanding
    And business invoice "inv-1" reports "10.00" GBP overpaid

  Scenario: One payment settles several invoices
    Given business invoice "inv-1" for "30.00" GBP is open
    And business invoice "inv-2" for "20.00" GBP is open
    When payment "pay-1" of "50.00" GBP is captured and pays "30.00" GBP towards business invoice "inv-1"
    And payment "pay-1" pays "20.00" GBP towards business invoice "inv-2"
    Then business invoice "inv-1" has "0.00" GBP outstanding
    And business invoice "inv-2" has "0.00" GBP outstanding

  Scenario: Late-payment interest is invoiced to its own income account
    Given a business ledger on the merchant chart
    When late-payment interest of "12.50" GBP is invoiced on business invoice "inv-1"
    Then the marketplace books show "revenue:late_payment_interest" at "-12.50" GBP
    And the marketplace books show "accounts_receivable" at "12.50" GBP

  Scenario: One payment cannot fund several invoices beyond what was captured
    Each invoice's allocation sees only its own obligation, so the consumer
    passes the payment's capacity: what it captured, and what it has already
    offered to other invoices. An allocation that would take the payment past
    its capture is refused, because the caller can still act on the refusal:
    nothing is allocated, and the second invoice stays fully open.

    Given business invoice "inv-1" for "30.00" GBP is open
    And business invoice "inv-2" for "30.00" GBP is open
    When payment "pay-1" of "50.00" GBP is captured and pays "30.00" GBP towards business invoice "inv-1"
    And payment "pay-1" tries to pay "30.00" GBP towards business invoice "inv-2"
    Then the allocation of payment "pay-1" to business invoice "inv-2" is refused
    And business invoice "inv-2" has "30.00" GBP outstanding

  @gap
  Scenario: A write-off carries the tax relief the consumer supplies
    Whether writing off a debt relieves its tax, and when, is a
    jurisdictional decision the consumer makes. Here the consumer supplies
    the relief: the invoice's 20.00 GBP of tax. The core has no way to accept
    it yet: a write-off reverses no supply, so it cannot carry a tax
    breakdown, and the tax stays owed. A proposed `write_off_tax_relief`
    transaction type carries the relief the consumer supplies, within the
    tax the invoice booked.

    Given a business ledger on the merchant chart
    And business invoice "inv-1" for "100.00" GBP plus "20.00" GBP VAT is booked for customer "cust-a"
    When business invoice "inv-1" is written off as a bad debt of "120.00" GBP, the consumer relieving "20.00" GBP of VAT
    Then the marketplace books show "tax_liability:VAT" at "0.00" GBP
    And the marketplace books show "bad_debt" at "100.00" GBP

  # --- Billed in EUR, paid out in GBP --------------------------------------

  Scenario: A refund goes back in the currency the customer paid
    Given a business ledger on the merchant chart
    And a "100.00" EUR card charge "ch_eur_1" is booked at "0.85" GBP per EUR
    When the buyer is refunded "30.00" EUR on card charge "ch_eur_1" through the provider
    Then the marketplace books show "refunds" at "30.00" EUR
    And the marketplace books show "gateway_clearing:stripe" at "70.00" EUR

  @gap
  Scenario: A EUR charge paid out in GBP reconciles at the conversion rate
    The provider converts the charge and pays it out in GBP. The core has no
    conversion in settlement yet: it compares the GBP line with the EUR
    charge and can only call it a mismatch, so every converted charge is a
    discrepancy. A proposed settlement line carries the provider's rate, and
    the match compares amounts in one currency.

    Given a business ledger on the merchant chart
    And a "100.00" EUR card charge "ch_eur_1" is booked at "0.85" GBP per EUR
    When the provider pays card charge "ch_eur_1" out as "86.00" GBP
    Then settlement line "ch_eur_1" is matched with no discrepancy

  @gap
  Scenario Outline: The GBP paid out for a EUR charge clears it, with the difference as an FX <result>
    The ledger keeps each currency apart and has no conversion yet, so the EUR
    charge stays in the gateway's clearing account forever and the GBP payout
    leaves the GBP clearing account short. A proposed `fx_conversion`
    transaction type clears both, with the difference to a proposed
    `fx_gain_loss` account.

    Given a business ledger on the merchant chart
    And a "100.00" EUR card charge "ch_eur_1" is booked at "0.85" GBP per EUR
    When the provider pays card charge "ch_eur_1" out as "<paid>" GBP
    Then the marketplace books show "fx_gain_loss" at "<fx>" GBP
    And the marketplace books show "gateway_clearing:stripe" at "0.00" EUR
    And the marketplace books show "gateway_clearing:stripe" at "0.00" GBP

    Examples:
      | paid  | fx    | result |
      | 86.00 | -1.00 | gain   |
      | 84.00 | 1.00  | loss   |

  # --- Webhooks: redelivery, ordering and outages -----------------------------

  Scenario: A refund confirmed after its acknowledgement succeeds
    Given a "50.00" GBP refund "ref-1" is requested against card charge "ch_1"
    And the provider acknowledges refund "ref-1"
    When the provider's refund-succeeded webhook for "ref-1" arrives
    Then refund "ref-1" has succeeded

  Scenario: A refund confirmed by webhook before its acknowledgement was recorded still succeeds
    The provider took the refund but timed out before answering, so no
    acknowledgement was recorded. Its webhook then reports the refund as
    succeeded, naming the provider's refund reference. The refund records the
    submission and the success together under that reference, so money that
    has left is recorded.

    Given a "50.00" GBP refund "ref-1" is requested against card charge "ch_1"
    And the provider times out before acknowledging refund "ref-1"
    When the provider's refund-succeeded webhook for "ref-1" arrives
    Then refund "ref-1" has succeeded

  Scenario: A late acknowledgement after the provider confirmed a refund changes nothing
    The acknowledgement can arrive after the webhook it should have preceded.
    It names the reference the refund already recorded, so it repeats a fact
    and changes nothing.

    Given a "50.00" GBP refund "ref-1" is requested against card charge "ch_1"
    And the provider times out before acknowledging refund "ref-1"
    And the provider's refund-succeeded webhook for "ref-1" arrives
    When the provider's late acknowledgement of refund "ref-1" arrives
    Then refund "ref-1" has succeeded

  @gap
  Scenario: A refund the provider fails after reporting success is recorded as failed
    A provider can report a refund as succeeded and later as failed, when the
    card it went to has been closed. The money is back with the merchant and
    still owed to the customer. A succeeded refund is final, and the core has
    no reversal of one yet, so the failure is refused. A proposed
    `refund.reversed` event posts a proposed `refund_reversal` transaction
    type, which takes the posted refund back out of the books.

    Given a business ledger on the merchant chart
    And a "50.00" GBP refund "ref-1" is requested against card charge "ch_1"
    And the provider acknowledges refund "ref-1"
    And the provider's refund-succeeded webhook for "ref-1" arrives
    And the merchant posts succeeded refund "ref-1"
    When the provider's refund-failed webhook for "ref-1" arrives
    Then refund "ref-1" has failed after succeeding
    And the marketplace books show "refunds" at "0.00" GBP
    And the marketplace books show "gateway_clearing:stripe" at "0.00" GBP
