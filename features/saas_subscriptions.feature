Feature: Subscription plans, seats, add-ons and coupons billed as invoices
  A subscription system owns plans, periods, trials and dunning policy. It rates
  each period and each mid-period change, then records the result as an order: a
  recurring invoice for a renewal, an adjustment for a plan or seat change, a
  credit note for a cancellation. The core checks the arithmetic, nets credits
  against charges, and collects what is due. Today it also works out the tax on
  a credit line from the line it credits.

  Plans used throughout: Team at 30.00 GBP a month and Business at 90.00 GBP a
  month, each plus 20% tax charged on top. The reporting add-on, sold only with
  Business, is 20.00 GBP a month plus tax. A mid-month change credits half of
  what the old plan charged and charges half of the new one.

  Scenario: An upgrade halfway through the month is charged at once, net of the unused time
    Given a renewal invoice charged:
      | line | net   | vat  |
      | Team | 30.00 | 6.00 |
    When a plan change is drafted
    And it credits "15.00" GBP of the "Team" line
    And it charges "Business" at "45.00" GBP plus "9.00" GBP of VAT
    And it is placed
    Then the document is due "36.00" GBP
    And the document's placement carries "6.00" GBP of VAT

  Scenario: A downgrade halfway through the month nets to customer credit with its tax
    Given a renewal invoice charged:
      | line     | net   | vat   |
      | Business | 90.00 | 18.00 |
    When a plan change is drafted
    And it credits "45.00" GBP of the "Business" line
    And it charges "Team" at "15.00" GBP plus "3.00" GBP of VAT
    And it is placed
    Then the document is due "0.00" GBP
    And the document raises customer credit of "36.00" GBP carrying "6.00" GBP of VAT

  Scenario: Downgrading to Team credits the unused Business-only add-on too
    Which add-ons a plan allows is the subscription system's rule. The money side is
    one more credit line, against the add-on's own line, at the add-on's own tax.

    Given a renewal invoice charged:
      | line      | net   | vat   |
      | Business  | 90.00 | 18.00 |
      | reporting | 20.00 | 4.00  |
    When a plan change is drafted
    And it credits "45.00" GBP of the "Business" line
    And it credits "10.00" GBP of the "reporting" line
    And it charges "Team" at "15.00" GBP plus "3.00" GBP of VAT
    And it is placed
    Then the document is due "0.00" GBP
    And the document raises customer credit of "48.00" GBP carrying "8.00" GBP of VAT

  Scenario: Seats added halfway through the month are charged per seat
    Given a renewal invoice charged:
      | line  | net   | vat   |
      | seats | 50.00 | 10.00 |
    When a plan change is drafted
    And it charges 3 "seats" at "5.00" GBP each plus "3.00" GBP of VAT
    And it is placed
    Then the document is due "18.00" GBP

  Scenario: Two changes in one month cannot credit a line beyond what it charged
    The subscription system's own record of what each line has had credited is the
    position it hands in; the core refuses a credit past it rather than capping.

    Given a renewal invoice charged:
      | line | net   | vat  |
      | Team | 30.00 | 6.00 |
    And a plan change credited "20.00" GBP of the "Team" line
    When a plan change is drafted
    Then crediting "10.01" GBP of the "Team" line is refused

  Scenario: A percentage coupon on a renewal line takes the tax down with it
    Given a renewal invoice is drafted
    When it charges "Business" at "90.00" GBP less a "20" percent coupon, plus "14.40" GBP of VAT
    And it is placed
    Then the document is due "86.40" GBP
    And the document's placement carries "14.40" GBP of VAT

  Scenario: An annual plan is booked to deferred revenue with its tax owed at once
    Given the books recognise subscription revenue over the term
    And a renewal invoice charged:
      | line            | net    | vat    |
      | Business annual | 900.00 | 180.00 |
    When the invoice is booked
    Then the books show "deferred_revenue" at "-900.00" GBP
    And the books show "tax_liability:VAT" at "-180.00" GBP
    And the books show "accounts_receivable" at "1080.00" GBP

  Scenario: Cancelling a monthly plan halfway credits the customer's balance and relieves its tax
    Given the books recognise subscription revenue at the invoice
    And a renewal invoice charged:
      | line | net   | vat  |
      | Team | 30.00 | 6.00 |
    And the invoice is booked
    When a cancellation credit note is drafted
    And it credits "15.00" GBP of the "Team" line
    And it is placed
    And its credit is posted to the customer's balance
    Then the books show "tax_liability:VAT" at "-3.00" GBP
    And the books show "credit_notes" at "15.00" GBP
    And the books show "customer_balance:internal" at "-18.00" GBP

  Scenario: A gift card is store credit that pays the order and leaves the sale's tax untouched
    A gift card is a payment instrument, not a discount. Held as store credit on
    the customer's balance, it settles what the invoice owes, tax is due on the
    full sale, and what it does not spend stays on the balance.

    Given the books recognise subscription revenue at the invoice
    And the customer's balance holds "10.00" GBP of store credit
    And a renewal invoice is drafted
    And it charges "Starter" at "8.50" GBP including "1.42" GBP of "VAT" tax
    And it is placed
    And the invoice is booked
    When the store credit pays what the invoice owes
    Then the invoice is paid
    And the books show "tax_liability:VAT" at "-1.42" GBP
    And the books show "revenue" at "-7.08" GBP
    And the customer's balance still holds "1.50" GBP
    And spending "2.00" GBP more of the store credit is refused

  Scenario: A downgrade credit larger than the new plan's charge still raises customer credit
    A credit line returns money the customer already paid, so a corrective
    document that nets below zero on its credit lines owes the excess back.

    Given a renewal invoice charged:
      | line     | net   | vat  |
      | Business | 90.00 | 0.00 |
    When a plan change is drafted
    And it credits "45.00" GBP of the "Business" line
    And it charges "Team" at "15.00" GBP plus "0.00" GBP of VAT
    And it is placed
    Then the document is due "0.00" GBP
    And the document raises customer credit of "30.00" GBP carrying "0.00" GBP of VAT

  Scenario: A discount larger than a renewal never becomes customer credit
    A discount reduces a price; it is not money the customer holds. Placement
    refuses a discount larger than the charges it discounts, on every origin,
    so the credit a document raises never exceeds what its credit lines
    return. Capping a discount at the invoice and recording what was forfeited
    is the consumer's job, done before the discount is applied.

    Given a renewal invoice is drafted
    When it charges "Starter" at "8.50" GBP plus "0.00" GBP of VAT
    And a "10.00" GBP discount labelled "TENOFF" is applied to it
    And it is placed, or refused
    Then placing it is refused because the discount exceeds its charges
    And the discount raises no customer credit

  Scenario: Each part of a refund goes back to the instrument that paid it
    How a refund is split across the instruments that paid is the consumer's
    policy, and the consumer states the split. Here it returns each part to
    where it came from, by hand: the card part is a gateway refund, and the
    store-credit part reverses the balance application and its allocation.
    No saga coordinates the two parts. The card refund here is only requested:
    its allocation is reversed when it succeeds, so the invoice still has the
    card's 5.00 allocated. A consumer would usually reverse the store-credit
    part only after the card refund succeeds; this shows the operations.

    Given the customer's balance holds "5.00" GBP of store credit
    And a renewal invoice is drafted
    And it charges "Starter" at "10.00" GBP including "1.67" GBP of "VAT" tax
    And it is placed
    And it is paid "5.00" GBP by card and "5.00" GBP by store credit
    When the consumer refunds "5.00" GBP to the card and "5.00" GBP to the store credit
    Then the card part of the refund is accepted
    And the customer's balance still holds "5.00" GBP
    And the invoice has "5.00" GBP allocated

  @gap
  Scenario: Cancelling an annual plan takes the unused part out of deferred revenue
    Three of twelve months have been recognised. The nine unused months were
    never revenue, so crediting them must reduce deferred revenue. The core's
    credit-note fact always debits the contra-income account, so deferred
    revenue keeps the 675.00 GBP that will never be earned, income goes 675.00
    GBP below what was recognised, and the refunded months would later be
    released from deferred revenue as if they had been served. A pro-rata
    refund of a consumer membership deferred over its term breaks the same way.
    The core has no reversal posting for deferred revenue yet: a proposed one
    carries the account the supply was placed to onto the reversal, so the
    unearned part debits deferred revenue and only the recognised part
    reverses income.

    Given the books recognise subscription revenue over the term
    And a renewal invoice charged:
      | line            | net    | vat    |
      | Business annual | 900.00 | 180.00 |
    And the invoice is booked
    And "225.00" GBP of it has been recognised as revenue
    When a cancellation credit note is drafted
    And it credits "675.00" GBP of the "Business annual" line
    And it is placed
    And its credit is posted to the customer's balance
    Then the books show "tax_liability:VAT" at "-45.00" GBP
    And the books show "deferred_revenue" at "0.00" GBP
    And the books show "credit_notes" at "0.00" GBP

  @gap
  Scenario: An expired invoice the consumer reinstates when the money arrives can be paid
    Dunning retried, the payment window passed and the invoice expired. A
    business customer then pays the overdue invoice, and the consumer decides
    to reinstate it: whether late money revives an expired invoice is the
    consumer's dunning policy. The core has no way to accept that decision yet.
    Expiry is final, so the allocation records the money but the invoice can
    never be marked paid, and nothing that acts on billing.order.marked_paid ever
    fires. A proposed reinstatement lets the consumer reopen an expired order
    when money arrives against it, so it can then be marked paid.

    Given a renewal invoice is drafted
    And it charges "Team" at "30.00" GBP plus "6.00" GBP of VAT
    And it is placed
    And dunning gives up and the invoice expires
    When the customer pays "36.00" GBP against the invoice and the consumer reinstates it
    Then the invoice is paid

  @gap
  Scenario: Order settlement accepts the consumer's payment terms for each order
    How long an order has to be paid is the consumer's policy: one business
    gives self-serve checkouts one day and invoices thirty. The core has no way
    to accept terms per order yet. The settlement saga is built with one
    payment window for every order, its factory sees only saga state, and
    neither the order nor billing.order.placed carries payment terms, so the terms the
    consumer states have nowhere to go. A proposed per-order payment term,
    carried with the order to the saga, arms the deadline the consumer gave.

    Given order settlement gives every order "1" day to pay
    When a renewal invoice of "36.00" GBP payable within "30" days is placed
    Then the invoice must be paid within "30" days of placement

  @gap
  Scenario: Seats added for part of a month keep their seat count on the line
    Three seats at 10.00 GBP a month, added for 17 of 31 days, cost 16.45 GBP
    (30.00 x 17 / 31, rounded once). A line must total exactly quantity times
    unit amount, so the subscription system has to choose between 3 seats at
    5.48 GBP (16.44 GBP, a penny short) and 1 unit of 16.45 GBP (the seat count
    lost from the invoice). Usage rated at a sub-penny rate needs the same
    thing: 1,234,567 tokens at 0.000002 GBP each are 2.469134 GBP, billed as
    2.47 GBP with the quantity and the rate kept on the line. The core has no
    line whose total may be the rounded product yet: a proposed line total is
    quantity times unit amount, times any proration factor, rounded to the
    currency once.

    Given a renewal invoice is drafted
    When it charges 3 "seats" at "10.00" GBP each for 17 of 31 days, "16.45" GBP in all
    Then the seat line keeps 3 seats and totals "16.45" GBP
