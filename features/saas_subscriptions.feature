Feature: Billing a software subscription: plans, seats, add-ons and coupons
  A software business sells monthly and annual plans. Its own subscription system
  decides the plans, the billing periods, the trials and what to do when a payment
  fails. For each renewal or change it works out the prices and hands the billing
  core a document: an invoice for a renewal, an adjustment when the customer changes
  plan or seats, or a credit note when they cancel. The core checks the sums, sets
  any credits against the charges, and collects what is left to pay. When part of an
  earlier charge is credited, the tax on that credit is worked out from the line it
  credits.

  The plans used throughout: Team at 30.00 GBP a month and Business at 90.00 GBP a
  month, each with 20% VAT on top. The reporting add-on is sold only with Business,
  at 20.00 GBP a month plus VAT. A change halfway through the month credits half of
  what the old plan charged and charges half of the new one.

  Scenarios tagged @gap describe behaviour the core doesn't have yet. The default run
  leaves them out, `composer test:gaps` runs them, and each fails until it is built.

  Scenario: An upgrade halfway through the month is charged straight away, less the unused time
    Given a renewal invoice charged:
      | line | net   | vat  |
      | Team | 30.00 | 6.00 |
    When the customer changes plan halfway through the month
    And it credits "15.00" GBP for the unused "Team" time
    And it charges "Business" at "45.00" GBP plus "9.00" GBP of VAT
    And it is issued
    Then the customer owes "36.00" GBP on it
    And that includes "6.00" GBP of VAT

  Scenario: A downgrade halfway through the month leaves the customer in credit, with its VAT
    Customer credit is money the business owes the customer. It is kept on their
    balance and spent on later invoices.

    Given a renewal invoice charged:
      | line     | net   | vat   |
      | Business | 90.00 | 18.00 |
    When the customer changes plan halfway through the month
    And it credits "45.00" GBP for the unused "Business" time
    And it charges "Team" at "15.00" GBP plus "3.00" GBP of VAT
    And it is issued
    Then the customer owes "0.00" GBP on it
    And the customer is owed "36.00" GBP of credit, including "6.00" GBP of VAT

  Scenario: Downgrading to Team also credits the unused Business-only add-on
    Which add-ons a plan allows is the subscription system's rule. For the money, it
    is one more credit, against the add-on's own line and at the add-on's own VAT.

    Given a renewal invoice charged:
      | line      | net   | vat   |
      | Business  | 90.00 | 18.00 |
      | reporting | 20.00 | 4.00  |
    When the customer changes plan halfway through the month
    And it credits "45.00" GBP for the unused "Business" time
    And it credits "10.00" GBP for the unused "reporting" time
    And it charges "Team" at "15.00" GBP plus "3.00" GBP of VAT
    And it is issued
    Then the customer owes "0.00" GBP on it
    And the customer is owed "48.00" GBP of credit, including "8.00" GBP of VAT

  Scenario: Seats added halfway through the month are charged per seat
    Given a renewal invoice charged:
      | line  | net   | vat   |
      | seats | 50.00 | 10.00 |
    When the customer adds seats halfway through the month
    And it charges 3 "seats" at "5.00" GBP each plus "3.00" GBP of VAT
    And it is issued
    Then the customer owes "18.00" GBP on it

  Scenario: Two changes in one month can't credit a line for more than it charged
    The subscription system keeps track of how much of each line has been credited
    already, and tells the core. The core refuses a credit beyond what is left. It
    doesn't quietly reduce it.

    Given a renewal invoice charged:
      | line | net   | vat  |
      | Team | 30.00 | 6.00 |
    And an earlier plan change credited "20.00" GBP for the unused "Team" time
    When the customer changes plan again
    # 10.00 is left, so one penny more is too much
    Then crediting "10.01" GBP for the unused "Team" time is refused

  Scenario: A percentage coupon on a renewal brings the VAT down with the price
    90.00 less 20% is 72.00, and VAT at 20% on that is 14.40.

    Given the business starts a renewal invoice
    When it charges "Business" at "90.00" GBP with a "20" percent coupon, plus "14.40" GBP of VAT
    And it is issued
    Then the customer owes "86.40" GBP on it
    And that includes "14.40" GBP of VAT

  Scenario: An annual plan is held as deferred revenue, but its VAT is owed straight away
    Deferred revenue is money taken for a service not yet delivered. It becomes
    revenue month by month as the year is served.

    Given the business recognises subscription revenue over the term
    And a renewal invoice charged:
      | line            | net    | vat    |
      | Business annual | 900.00 | 180.00 |
    When the invoice is booked
    Then the books show "900.00" GBP of deferred revenue
    And the books show "180.00" GBP of VAT owed
    And the books show the customer owing "1080.00" GBP

  Scenario: Cancelling a monthly plan halfway gives the customer credit and takes back its VAT
    Given the business recognises subscription revenue when it invoices
    And a renewal invoice charged:
      | line | net   | vat  |
      | Team | 30.00 | 6.00 |
    And the invoice is booked
    When the customer cancels halfway through the month
    And it credits "15.00" GBP for the unused "Team" time
    And it is issued
    And its credit is added to the customer's balance
    Then the books show "3.00" GBP of VAT owed
    And the books show "15.00" GBP of credit notes
    And the books show "18.00" GBP of credit held for the customer

  Scenario: A gift card pays the invoice as store credit and leaves the sale's VAT untouched
    A gift card is a way to pay, not a discount. The business holds it as store
    credit on the customer's balance. It pays what the invoice owes, VAT is still due
    on the whole sale, and whatever isn't spent stays on the balance.

    Given the business recognises subscription revenue when it invoices
    And the customer's balance holds "20.00" GBP of store credit
    And the business starts a renewal invoice
    And it charges "Starter" at "12.00" GBP including "2.00" GBP of "VAT" tax
    And it is issued
    And the invoice is booked
    When the store credit pays what the invoice owes
    Then the invoice is paid
    And the books show "2.00" GBP of VAT owed
    And the books show "10.00" GBP of revenue
    And the customer's balance still holds "8.00" GBP
    And spending "10.00" GBP more of the store credit is refused

  Scenario: A downgrade that credits more than the new plan costs leaves the customer in credit
    A credit gives back money the customer has already paid. So when an adjustment's
    credits are bigger than its charges, the business owes the difference back.

    Given a renewal invoice charged:
      | line     | net   | vat  |
      | Business | 90.00 | 0.00 |
    When the customer changes plan halfway through the month
    And it credits "45.00" GBP for the unused "Business" time
    And it charges "Team" at "15.00" GBP with no VAT
    And it is issued
    Then the customer owes "0.00" GBP on it
    And the customer is owed "30.00" GBP of credit, with no VAT

  Scenario: A discount bigger than the invoice never turns into customer credit
    A discount lowers a price. It is not money the customer holds. So the core
    refuses to issue any document whose discount is bigger than the charges it
    discounts, and the credit a document raises is never more than its credits give
    back. If the business wants to cap a discount at the invoice total, and record
    what the customer missed out on, it does that before applying the discount.

    Given the business starts a renewal invoice
    When it charges "Starter" at "5.00" GBP with no VAT
    And a "10.00" GBP discount labelled "TENOFF" is applied to it
    And the business tries to issue it
    Then issuing it is refused because the discount is bigger than its charges
    And the discount gives the customer no credit

  Scenario: Each part of a refund goes back to the way it was paid
    The business decides how to split a refund between the ways the customer paid,
    and tells the core. Here each part goes back where it came from, by hand. The
    card part is refunded through the payment provider. The store-credit part goes
    back on the customer's balance and comes off what the invoice has been paid.
    Nothing ties the two parts together.

    The card refund is only requested here. It comes off the invoice once it
    succeeds, so the invoice still shows the card's 6.00 paid. In practice the
    business would usually return the store credit only after the card refund
    succeeds. This scenario just shows the steps.

    Given the customer's balance holds "6.00" GBP of store credit
    And the business starts a renewal invoice
    And it charges "Starter" at "12.00" GBP including "2.00" GBP of "VAT" tax
    And it is issued
    And it is paid "6.00" GBP by card and "6.00" GBP by store credit
    When the business refunds "6.00" GBP to the card and "6.00" GBP to the store credit
    Then the card refund is accepted
    And the customer's balance still holds "6.00" GBP
    And the invoice has had "6.00" GBP paid towards it

  @gap
  Scenario: Cancelling an annual plan takes the unused months out of deferred revenue
    Three of the twelve months have been served and recognised as revenue. The nine
    unused months were never revenue, so crediting them should reduce deferred
    revenue. Today the core always books a credit note against income instead. So
    deferred revenue keeps the 675.00 GBP that will never be earned, income drops
    675.00 GBP below what was recognised, and the refunded months would later be
    released as revenue as if they had been served. A pro-rata refund of a consumer
    membership spread over its term goes wrong in the same way.

    The fix being considered books the credit against the account the original sale
    went to. The unearned part then comes out of deferred revenue, and only the part
    already recognised reduces income.

    Given the business recognises subscription revenue over the term
    And a renewal invoice charged:
      | line            | net    | vat    |
      | Business annual | 900.00 | 180.00 |
    And the invoice is booked
    And "225.00" GBP of it has been recognised as revenue
    When the customer cancels after three months
    And it credits "675.00" GBP for the unused "Business annual" time
    And it is issued
    And its credit is added to the customer's balance
    Then the books show "45.00" GBP of VAT owed
    And the books show "0.00" GBP of deferred revenue
    And the books show "0.00" GBP of credit notes

  @gap
  Scenario: An expired invoice can be paid if the business reinstates it when the money arrives
    Dunning is chasing a customer for a payment that hasn't come. Here the business
    kept asking, the time to pay ran out, and the invoice expired. Then the customer,
    itself a business, pays the overdue invoice, and the business decides to
    reinstate it. Whether late money brings an expired invoice back is the business's
    own dunning policy.

    The core has no way to accept that decision yet. Expiry is final, so the payment
    is recorded against the invoice but the invoice can never be marked paid, and
    nothing waiting for it to be paid ever runs. The fix being considered lets the
    business reopen an expired invoice when money arrives for it.

    Given the business starts a renewal invoice
    And it charges "Team" at "30.00" GBP plus "6.00" GBP of VAT
    And it is issued
    And dunning gives up and the invoice expires
    When the customer pays "36.00" GBP towards the invoice and the business reinstates it
    Then the invoice is paid

  @gap
  Scenario: Each invoice can be given its own time to pay
    How long a customer has to pay is the business's choice. It might give a
    self-serve checkout one day and an invoice thirty. The core can't take payment
    terms for each order yet. Collection is set up with one time limit for every
    order, and an order carries no payment terms, so the terms the business gives
    have nowhere to go. The fix being considered carries payment terms with each
    order, so the deadline is the one the business gave.

    Given orders are given "1" day to pay by default
    When a renewal invoice of "36.00" GBP payable within "30" days is issued
    Then the invoice must be paid within "30" days of being issued

  @gap
  Scenario: Seats added part of the way through a month keep their seat count on the invoice
    Three seats at 10.00 GBP a month, added for 17 of the month's 31 days, cost
    16.45 GBP (30.00 x 17 / 31, rounded once). Today a line must total exactly its
    quantity times its unit price. So the subscription system has to choose between
    3 seats at 5.48 GBP (16.44 GBP, a penny short) and 1 unit at 16.45 GBP (losing
    the seat count from the invoice). Usage priced at a fraction of a penny has the
    same problem: 1,234,567 tokens at 0.000002 GBP each come to 2.469134 GBP, billed
    as 2.47 GBP with the quantity and the rate kept on the line.

    The fix being considered lets a line total be its quantity times its unit price,
    times any part-period factor, rounded to the penny once.

    Given the business starts a renewal invoice
    When it charges 3 "seats" at "10.00" GBP each for 17 of 31 days, "16.45" GBP in all
    Then the seat line keeps 3 seats and totals "16.45" GBP
