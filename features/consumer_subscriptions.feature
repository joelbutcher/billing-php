Feature: Consumer subscriptions and the tax on them
  A merchant sells a monthly box and an annual membership to consumers. Its
  subscription system rates each period and decides skips, pauses, quantity
  changes and dunning; the core records each period's invoice, the card charge
  that pays it, and every credit or refund against it. Tax is owed from the
  moment of supply, so whatever undoes part of a supply must relieve exactly
  the tax that part was booked with: no more, no less.

  Amounts are fictional. "VAT" is the merchant's home tax code, "VAT_ABROAD" the
  code for a subscriber's new country, and "REVERSE_CHARGE" a supply the
  customer accounts for itself.

  Scenario: A card refund stating the line's own tax relieves exactly the tax booked
    A full refund within the cooling-off period. The consumer works out the
    refund's tax from the line's credit position, which recovers the tax the
    line was booked with, and the refund records it.

    Given the merchant books subscriptions on the default chart
    And the subscriber pays "120.00" GBP for "membership-2027" on "2027-01-10", including "20.00" GBP of "VAT"
    When the merchant refunds "100.00" GBP net of "membership-2027" to the card on "2027-01-20", with the tax the line bore
    Then the merchant's books show "tax_liability:VAT" at "0.00" GBP
    And the merchant's books show "refunds" at "100.00" GBP
    And the merchant's books show "gateway_clearing:stripe" at "0.00" GBP

  Scenario: Pro-rata credits in thirds close the line's tax to the penny
    Given the merchant books subscriptions on the default chart
    And the subscriber pays for "membership-2027" on "2027-01-10": "100.00" GBP plus "20.00" GBP of "VAT"
    When a credit note credits "33.33" GBP net of "membership-2027" on "2027-05-01"
    And a credit note credits "33.33" GBP net of "membership-2027" on "2027-09-01"
    And a credit note credits "33.34" GBP net of "membership-2027" on "2027-12-01"
    Then the merchant's books show "tax_liability:VAT" at "0.00" GBP
    And the merchant's books show "credit_notes" at "100.00" GBP

  Scenario: A rate change before renewal leaves the old year's credit at the old rate
    Given the merchant books subscriptions on the default chart
    And the subscriber pays for "membership-2027" on "2027-01-10": "100.00" GBP plus "20.00" GBP of "VAT"
    And the subscriber pays for "membership-2028" on "2028-01-10": "100.00" GBP plus "17.50" GBP of "VAT"
    When a credit note credits "50.00" GBP net of "membership-2027" on "2028-02-01"
    Then the last credit note relieves "10.00" GBP of "VAT"
    And the merchant's books show "tax_liability:VAT" at "-27.50" GBP

  Scenario: A subscriber who moves abroad mid-term is credited at home and charged abroad
    Given the merchant books subscriptions on the default chart
    And the subscriber pays for "membership-2027" on "2027-01-10": "120.00" GBP plus "24.00" GBP of "VAT"
    When an adjustment on "2027-07-01" credits "60.00" GBP net of "membership-2027" and charges "60.00" GBP plus "13.80" GBP of "VAT_ABROAD"
    Then the merchant's books show "tax_liability:VAT" at "-12.00" GBP
    And the merchant's books show "tax_liability:VAT_ABROAD" at "-13.80" GBP
    And the merchant's books show "revenue" at "-120.00" GBP
    And the merchant's books show "accounts_receivable" at "1.80" GBP

  Scenario: Switching from monthly to annual mid-month nets the unused half month against the year
    Given the merchant books subscriptions on the default chart
    And the subscriber pays for "monthly-2027-03" on "2027-03-01": "10.00" GBP plus "2.00" GBP of "VAT"
    When an adjustment on "2027-03-16" credits "5.00" GBP net of "monthly-2027-03" and charges "100.00" GBP plus "20.00" GBP of "VAT"
    Then the merchant's books show "accounts_receivable" at "114.00" GBP
    And the merchant's books show "tax_liability:VAT" at "-21.00" GBP
    And the merchant's books show "revenue" at "-105.00" GBP

  Scenario: A reverse-charged membership books no tax but keeps its code for reporting
    Given the merchant books subscriptions on the default chart
    And the subscriber pays for "membership-business" on "2027-01-10": "100.00" GBP plus "0.00" GBP of "REVERSE_CHARGE"
    Then the placement of "membership-business" keeps "REVERSE_CHARGE" at "0.00" GBP for reporting
    And the merchant's books show "tax_liability:REVERSE_CHARGE" at "0.00" GBP
    And the merchant's books show "revenue" at "-100.00" GBP

  Scenario Outline: Line-level and invoice-level rounding each reverse exactly the tax booked
    Three boxes at 0.99 net each, with 20% tax rounded per line (0.60) or once
    for the invoice (0.594, so 0.59, with the penny taken off one line).

    Given the merchant books subscriptions on the default chart
    And the subscriber pays for "boxes-2027-02" on "2027-02-01" with these lines of "VAT":
      | line   | net  | tax       |
      | box-1  | 0.99 | 0.20      |
      | box-2  | 0.99 | 0.20      |
      | box-3  | 0.99 | <third>   |
    When a credit note credits every line of "boxes-2027-02" in full on "2027-02-10"
    Then the placement of "boxes-2027-02" keeps "VAT" at "<booked>" GBP for reporting
    And the merchant's books show "tax_liability:VAT" at "0.00" GBP

    Examples:
      | rounding      | third | booked |
      | per line      | 0.20  | 0.60   |
      | per invoice   | 0.19  | 0.59   |

  Scenario: Each period's output tax can be read from the ledger
    A credit raised in a later period is reported in that period.

    Given the merchant books subscriptions on the default chart
    And the subscriber pays for "membership-2027" on "2027-01-10": "100.00" GBP plus "20.00" GBP of "VAT"
    When a credit note credits "40.00" GBP net of "membership-2027" on "2027-02-15"
    Then the output tax booked in "2027-01" is "20.00" GBP
    And the output tax booked in "2027-02" is "-8.00" GBP

  Scenario Outline: A card refund of a taxed subscription records the tax the consumer states
    The consumer refunds part of a supply and states the tax inside the
    refund, with the line it reverses and that line's credit position. The
    refund checks the tax is within what the line has left to relieve, and the
    fact it produces carries it, so the merchant stops owing tax on money it
    has given back.

    Given the merchant books subscriptions on the default chart
    And the subscriber pays "<price>" GBP for "<item>" on "2027-01-10", including "<tax>" GBP of "VAT"
    When the gateway refunds "<refund>" GBP of "<item>" including "<refund tax>" GBP of "VAT" on "2027-01-20"
    Then the merchant's books show "tax_liability:VAT" at "<still owed>" GBP

    Examples:
      | case                         | item              | price  | tax   | refund | refund tax | still owed |
      | half of a damaged box        | coffee-2027-01    | 24.00  | 4.00  | 12.00  | 2.00       | -2.00      |
      | full refund within 14 days   | membership-2027   | 120.00 | 20.00 | 120.00 | 20.00      | 0.00       |

  @gap
  Scenario: A credit note built from a stale position cannot relieve more tax than the line booked
    Each credit note is its own document, so the core sees only the position it
    is handed. A position read before an earlier credit note was recorded lets
    the line be credited twice over, and relieves tax that was never booked.
    The core has no check across documents yet: a proposed guard refuses a
    credit that takes a line's credited net or relieved tax past what the line
    charged and booked, whatever position the credit was built from.

    Given the merchant books subscriptions on the default chart
    And the subscriber pays for "membership-2027" on "2027-01-10": "100.00" GBP plus "20.00" GBP of "VAT"
    And the merchant reads the credit position of "membership-2027"
    And a credit note credits "40.00" GBP net of "membership-2027" on "2027-02-01"
    When a credit note credits "100.00" GBP net of "membership-2027" on "2027-03-01" from the position read earlier
    Then that credit note is refused as more than "membership-2027" has left
    And the merchant's books show "tax_liability:VAT" at "-12.00" GBP

  Scenario: A pro-rata refund of a tax-inclusive price is credited for the gross and tax the consumer states
    Seven unused months of a 99.00 membership is 57.75 back to the card, 9.63
    of it tax; the consumer works out both figures. A credit line takes its net
    and its tax as stated, so the credit note returns exactly the money
    refunded. Deriving the tax from the original line instead would give 9.62,
    and the two would disagree by a penny.

    Given the merchant books subscriptions on the default chart
    And the subscriber pays "99.00" GBP for "membership-2027" on "2027-01-10", including "16.50" GBP of "VAT"
    When a credit note credits "57.75" GBP gross including "9.63" GBP of "VAT" of "membership-2027" on "2027-06-01"
    Then the last credit note returns "57.75" GBP including "9.63" GBP of "VAT"
