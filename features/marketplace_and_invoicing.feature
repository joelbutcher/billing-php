Feature: Marketplaces, business invoices, foreign currency and late webhooks
  A marketplace sells goods for several sellers in one checkout. It sells as
  each seller's agent: the money for the goods belongs to the seller and is
  paid on to them later, and the platform keeps only its commission. VAT is
  charged on that commission, never on the seller's goods.

  The same core also invoices business customers who have thirty days to pay.
  They pay part of an invoice, pay too much, pay several invoices at once,
  pay late and are charged interest, or never pay at all. Some customers are
  charged in euros while the provider pays the merchant in pounds. Payment
  providers tell us what happened through webhooks (messages they send to our
  system), and those can arrive twice, in the wrong order, or after a call to
  the provider timed out.

  Scenarios tagged @gap describe behaviour the core doesn't have yet. They are
  left out of the normal run, `composer test:gaps` runs them, and each one
  fails until the behaviour is built.

  # --- Marketplace -------------------------------------------------------

  Scenario: Each seller's share is owed to that seller, and VAT is due only on the commission
    Each seller's part of the checkout is its own order.

    Given a marketplace that sells as each seller's agent
    And order "order-a" from seller "seller_a" comes to "60.00" GBP, which is "54.00" GBP for the seller, "5.00" GBP commission and "1.00" GBP VAT on the commission
    And order "order-b" from seller "seller_b" comes to "40.00" GBP, which is "37.60" GBP for the seller, "2.00" GBP commission and "0.40" GBP VAT on the commission
    Then the platform owes seller "seller_a" "54.00" GBP
    And the platform owes seller "seller_b" "37.60" GBP
    And the platform has earned "5.00" GBP commission from seller "seller_a"
    And the platform has earned "2.00" GBP commission from seller "seller_b"
    And the platform owes "1.40" GBP of VAT
    And the platform is owed "100.00" GBP by the buyer

  Scenario: Refunding one seller's order leaves the other seller's share alone
    Given a marketplace that sells as each seller's agent
    And order "order-a" from seller "seller_a" comes to "60.00" GBP, which is "54.00" GBP for the seller, "5.00" GBP commission and "1.00" GBP VAT on the commission
    And order "order-b" from seller "seller_b" comes to "40.00" GBP, which is "37.60" GBP for the seller, "2.00" GBP commission and "0.40" GBP VAT on the commission
    When the buyer is refunded "40.00" GBP of order "order-b", including "0.40" GBP of VAT
    Then the platform owes seller "seller_b" "0.00" GBP
    And the platform has earned "0.00" GBP commission from seller "seller_b"
    And the platform owes seller "seller_a" "54.00" GBP
    And the platform owes "1.00" GBP of VAT

  Scenario: Paying a seller clears what the platform owed it
    Given a marketplace that sells as each seller's agent
    And order "order-a" from seller "seller_a" comes to "60.00" GBP, which is "54.00" GBP for the seller, "5.00" GBP commission and "1.00" GBP VAT on the commission
    When the platform pays seller "seller_a" "54.00" GBP on "2027-02-01"
    Then the platform owes seller "seller_a" "0.00" GBP
    And "54.00" GBP has been paid out of the account holding sellers' money

  Scenario: A refund that arrives twice is only counted once
    The provider sends the same refund again. By then the record of the
    seller's share has been rebuilt from its stored history alone. The refund
    is recognised as a repeat and gets the same split as the first time, so
    nothing more reaches the books.

    Given a marketplace that sells as each seller's agent
    And order "order-a" from seller "seller_a" comes to "60.00" GBP, which is "54.00" GBP for the seller, "5.00" GBP commission and "1.00" GBP VAT on the commission
    And the buyer is refunded "30.00" GBP of order "order-a", including "0.50" GBP of VAT
    When the refund for order "order-a" arrives again, after the seller's share is rebuilt from its stored history
    Then it is recognised as a repeat and given the same split as the first time
    And the platform owes seller "seller_a" "27.00" GBP

  @gap
  Scenario: Two sellers in the same order each have their share kept separately
    If one order holds lines from several sellers, each seller's share must
    be kept on its own, so that refunding one seller's line gives back only
    that seller's share. Today the core keeps one record of shares per order,
    so the second seller's share has nowhere to go. The proposal is a record
    per order and seller, with a new id prefix, leaving the existing
    `agency_placement:` ids as they are.

    Given a marketplace that sells as each seller's agent
    And order "order-1" from seller "seller_a" comes to "60.00" GBP, which is "54.00" GBP for the seller, "5.00" GBP commission and "1.00" GBP VAT on the commission
    When order "order-1" from seller "seller_b" comes to "40.00" GBP, which is "37.60" GBP for the seller, "2.00" GBP commission and "0.40" GBP VAT on the commission
    Then each seller's share of order "order-1" is kept separately
    And the platform owes seller "seller_b" "37.60" GBP

  @gap
  Scenario: A chargeback after the seller was paid can be passed on to the seller
    A chargeback is when the card scheme takes the buyer's money back. Here
    it happens after the platform has already paid the seller. Who bears the
    loss is up to the platform's terms with its sellers. In this case the
    terms put the seller's share on the seller, who then owes it to the
    platform until it is recovered. Today the core can't do this: it books
    the whole chargeback as the platform's own loss. The proposal is a way to
    recover a named amount from the seller.

    Given a marketplace that sells as each seller's agent
    And order "order-a" from seller "seller_a" comes to "60.00" GBP, which is "54.00" GBP for the seller, "5.00" GBP commission and "1.00" GBP VAT on the commission
    And the platform pays seller "seller_a" "54.00" GBP on "2027-02-01"
    When the buyer's card payment for order "order-a" is charged back for "60.00" GBP, and the platform's seller terms put "54.00" GBP of it on the seller
    Then seller "seller_a" owes the platform "54.00" GBP

  # --- Business invoices with thirty days to pay ---------------------------

  Scenario: A part payment leaves the rest to pay, and paying too much is reported
    Given invoice "inv-1" is for "100.00" GBP
    When payment "pay-1" takes "40.00" GBP from the customer and puts "40.00" GBP towards invoice "inv-1"
    Then "60.00" GBP of invoice "inv-1" is still unpaid
    When payment "pay-2" takes "70.00" GBP from the customer and puts "70.00" GBP towards invoice "inv-1"
    Then invoice "inv-1" is paid in full
    And "10.00" GBP was overpaid on invoice "inv-1"

  Scenario: One payment pays several invoices
    Given invoice "inv-1" is for "30.00" GBP
    And invoice "inv-2" is for "20.00" GBP
    When payment "pay-1" takes "50.00" GBP from the customer and puts "30.00" GBP towards invoice "inv-1"
    And payment "pay-1" puts "20.00" GBP towards invoice "inv-2"
    Then invoice "inv-1" is paid in full
    And invoice "inv-2" is paid in full

  Scenario: Interest for paying late is booked to its own income account
    Given a merchant's ledger
    When the customer is invoiced "10.00" GBP of interest for paying invoice "inv-1" late
    Then "10.00" GBP is booked as income to "revenue:late_payment_interest"
    And the merchant is owed "10.00" GBP for it

  Scenario: One payment can't be put towards invoices for more than it took
    Each invoice only knows about itself, so the merchant tells it how much
    the payment took and how much of that has already gone to other invoices.
    Putting more than is left towards an invoice is refused. Nothing is put
    towards it, so the second invoice is still unpaid and the merchant can
    decide what to do.

    Given invoice "inv-1" is for "30.00" GBP
    And invoice "inv-2" is for "30.00" GBP
    When payment "pay-1" takes "50.00" GBP from the customer and puts "30.00" GBP towards invoice "inv-1"
    And payment "pay-1" tries to put "30.00" GBP towards invoice "inv-2"
    Then putting payment "pay-1" towards invoice "inv-2" is refused
    And "30.00" GBP of invoice "inv-2" is still unpaid

  @gap
  Scenario: Writing off a bad debt can take back the VAT on it
    A bad debt is an invoice the merchant gives up on collecting. Whether the
    merchant gets back the VAT it owed on that invoice, and when, depends on
    the tax rules where it trades, so the merchant decides and says how much.
    Today the core can't record that: a write-off carries no tax, so the VAT
    stays owed. The proposal is a `write_off_tax_relief` transaction type for
    the VAT the merchant claims back, up to the VAT the invoice charged.

    Given a merchant's ledger
    And the merchant invoices customer "cust-a" "120.00" GBP on invoice "inv-1", including "20.00" GBP of VAT
    When the merchant writes off invoice "inv-1" as a bad debt of "120.00" GBP, and claims back "20.00" GBP of VAT
    Then the merchant no longer owes any VAT
    And the merchant has lost "100.00" GBP to bad debt

  # --- Charged in euros, paid out in pounds --------------------------------

  Scenario: A refund goes back in the currency the customer paid in
    Given a merchant's ledger
    And card charge "ch_eur_1" takes "100.00" EUR from the customer, at "0.85" GBP to the euro
    When the customer is refunded "30.00" EUR of card charge "ch_eur_1"
    Then the merchant's refunds come to "30.00" EUR
    And the provider holds "70.00" EUR for the merchant

  @gap
  Scenario: A euro charge paid out in pounds matches at the provider's rate
    The provider converts the charge and pays it out in pounds. Today the
    core compares the pounds paid out with the euros charged, sees different
    amounts, and flags every converted charge as a mismatch. The proposal is
    for each payout line to carry the provider's rate, so both amounts are
    compared in one currency.

    Given a merchant's ledger
    And card charge "ch_eur_1" takes "100.00" EUR from the customer, at "0.85" GBP to the euro
    When the provider pays card charge "ch_eur_1" out as "86.00" GBP
    Then the payout matches card charge "ch_eur_1" with nothing to look into

  @gap
  Scenario Outline: The pounds paid out for a euro charge clear it, and the difference is an exchange <result>
    At 0.85 GBP to the euro, the 100.00 EUR charge is worth 85.00 GBP.
    Today the ledger keeps each currency apart and can't convert between
    them. The euros sit with the provider in the books forever, and the
    pounds paid out leave the pounds account short. The proposal is an
    `fx_conversion` transaction type that clears both, with the difference
    booked to a new `fx_gain_loss` account.

    Given a merchant's ledger
    And card charge "ch_eur_1" takes "100.00" EUR from the customer, at "0.85" GBP to the euro
    When the provider pays card charge "ch_eur_1" out as "<paid>" GBP
    Then the difference of "1.00" GBP is booked to "fx_gain_loss" as a <result>
    And the provider holds "0.00" EUR for the merchant
    And the provider holds "0.00" GBP for the merchant

    Examples:
      | paid  | result |
      | 86.00 | gain   |
      | 84.00 | loss   |

  # --- Refund webhooks that arrive twice, late or out of order -------------

  Scenario: A refund the provider confirms after accepting it succeeds
    Given the merchant asks the provider to refund "50.00" GBP of card charge "ch_1" as refund "ref-1"
    And the provider accepts refund "ref-1"
    When the provider's webhook saying refund "ref-1" succeeded arrives
    Then refund "ref-1" has succeeded

  Scenario: A refund still succeeds when the provider confirms it before we recorded that it was accepted
    The provider took the refund but timed out before replying, so we never
    recorded that it was accepted. Its webhook then says the refund succeeded
    and gives the provider's reference for it. The refund records both at
    once under that reference, because the money has gone.

    Given the merchant asks the provider to refund "50.00" GBP of card charge "ch_1" as refund "ref-1"
    And the provider times out before accepting refund "ref-1"
    When the provider's webhook saying refund "ref-1" succeeded arrives
    Then refund "ref-1" has succeeded

  Scenario: A late reply accepting a refund that has already succeeded changes nothing
    The provider's reply can arrive after the webhook it should have come
    before. It gives the same reference the refund already has, so it tells
    us nothing new.

    Given the merchant asks the provider to refund "50.00" GBP of card charge "ch_1" as refund "ref-1"
    And the provider times out before accepting refund "ref-1"
    And the provider's webhook saying refund "ref-1" succeeded arrives
    When the provider's late reply accepting refund "ref-1" arrives
    Then refund "ref-1" has succeeded

  Scenario: A refund that fails after it succeeded is recorded as reversed
    A provider can say a refund succeeded and later say it failed, for
    example because the card it went to has been closed. The money is back
    with the merchant and still owed to the customer. The refund is recorded
    as reversed, not failed, because money did move. The refund stays in the
    books and a reversal takes it back out.

    Given a merchant's ledger
    And the merchant asks the provider to refund "50.00" GBP of card charge "ch_1" as refund "ref-1"
    And the provider accepts refund "ref-1"
    And the provider's webhook saying refund "ref-1" succeeded arrives
    And the merchant records refund "ref-1" in its books
    When the provider's webhook saying refund "ref-1" failed arrives
    And the merchant records the reversal of refund "ref-1" in its books
    Then refund "ref-1" has been reversed
    And the merchant's refunds come to "0.00" GBP
    And the provider holds "0.00" GBP for the merchant
