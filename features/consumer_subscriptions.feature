Feature: Consumer subscriptions and the tax on them
  A merchant sells a monthly box and an annual membership to consumers. Its own
  subscription system prices each period and decides skips, pauses, quantity
  changes and retries of failed payments. The core records each period's
  invoice, the card payment that pays it, and every credit or refund against it.

  Tax is owed from the moment of sale. So when the merchant gives back part of a
  sale, it must take off exactly the tax that part was charged with: no more,
  no less.

  Amounts are fictional. "VAT" is the merchant's home tax, "VAT_ABROAD" the tax
  in a subscriber's new country, and "REVERSE_CHARGE" a sale where the business
  customer pays the tax itself.

  Background:
    Given the merchant keeps its books on the standard chart of accounts

  Scenario: A refund that carries the tax charged on it clears the VAT owed
    A full refund within the cooling-off period. The merchant's system works out
    the refund's tax from what the membership was charged, and the refund
    carries it.

    Given the subscriber pays "120.00" GBP for "membership-2027" on "2027-01-10", including "20.00" GBP of "VAT"
    When the merchant refunds "100.00" GBP of "membership-2027" before tax to the card on "2027-01-20", with the tax charged on it
    Then the merchant owes no "VAT"
    And the merchant has refunded "100.00" GBP of sales
    And nothing is left with the card provider

  Scenario: Three credits of a third each take off all the VAT, to the penny
    100.00 does not split into equal thirds, so the last credit carries the
    extra penny.

    Given the subscriber pays "100.00" GBP plus "20.00" GBP of "VAT" for "membership-2027" on "2027-01-10"
    When a credit note credits "33.33" GBP of "membership-2027" before tax on "2027-05-01"
    And a credit note credits "33.33" GBP of "membership-2027" before tax on "2027-09-01"
    And a credit note credits "33.34" GBP of "membership-2027" before tax on "2027-12-01"
    Then the merchant owes no "VAT"
    And the merchant has credited "100.00" GBP of sales

  Scenario: After a rate change, a credit against last year is taken off at last year's rate
    Given the subscriber pays "100.00" GBP plus "20.00" GBP of "VAT" for "membership-2027" on "2027-01-10"
    And the subscriber pays "100.00" GBP plus "17.50" GBP of "VAT" for "membership-2028" on "2028-01-10"
    When a credit note credits "50.00" GBP of "membership-2027" before tax on "2028-02-01"
    Then the credit note takes "10.00" GBP off the "VAT" owed
    And the merchant owes "27.50" GBP of "VAT"

  Scenario: A subscriber who moves abroad mid-term is credited at home and charged abroad
    Given the subscriber pays "120.00" GBP plus "24.00" GBP of "VAT" for "membership-2027" on "2027-01-10"
    When an adjustment on "2027-07-01" credits "60.00" GBP of "membership-2027" before tax and charges "60.00" GBP plus "15.00" GBP of "VAT_ABROAD"
    Then the merchant owes "12.00" GBP of "VAT"
    And the merchant owes "15.00" GBP of "VAT_ABROAD"
    And the merchant has earned "120.00" GBP
    And the subscriber owes "3.00" GBP

  Scenario: Switching from monthly to annual halfway through a month sets the unused half month against the year
    Given the subscriber pays "10.00" GBP plus "2.00" GBP of "VAT" for "monthly-2027-03" on "2027-03-01"
    When an adjustment on "2027-03-16" credits "5.00" GBP of "monthly-2027-03" before tax and charges "100.00" GBP plus "20.00" GBP of "VAT"
    Then the subscriber owes "114.00" GBP
    And the merchant owes "21.00" GBP of "VAT"
    And the merchant has earned "105.00" GBP

  Scenario: A reverse-charged membership owes no tax but keeps its tax code for the tax return
    Given the subscriber pays "100.00" GBP plus "0.00" GBP of "REVERSE_CHARGE" for "membership-business" on "2027-01-10"
    Then the invoice for "membership-business" shows "0.00" GBP of "REVERSE_CHARGE"
    And the merchant owes no "REVERSE_CHARGE"
    And the merchant has earned "100.00" GBP

  Scenario Outline: Crediting a whole invoice takes off exactly the tax it was charged, however it was rounded
    Three boxes at 0.99 each before tax, with 20% tax. Rounded on each line, that
    is 0.20 a line and 0.60 in all. Rounded once for the invoice, it is 0.594, so
    0.59, and one line carries a penny less.

    Given the subscriber pays for "boxes-2027-02" on "2027-02-01", with "VAT" on each line:
      | line   | net  | tax       |
      | box-1  | 0.99 | 0.20      |
      | box-2  | 0.99 | 0.20      |
      | box-3  | 0.99 | <third>   |
    When a credit note credits every line of "boxes-2027-02" in full on "2027-02-10"
    Then the invoice for "boxes-2027-02" shows "<charged>" GBP of "VAT"
    And the merchant owes no "VAT"

    Examples:
      | rounding      | third | charged |
      | per line      | 0.20  | 0.60    |
      | per invoice   | 0.19  | 0.59    |

  Scenario: Each month's output tax can be read from the books
    Output tax is the tax the merchant owes on its sales. A credit raised in a
    later month counts in that month, not the month of the sale.

    Given the subscriber pays "100.00" GBP plus "20.00" GBP of "VAT" for "membership-2027" on "2027-01-10"
    When a credit note credits "40.00" GBP of "membership-2027" before tax on "2027-02-15"
    Then the output tax for "2027-01" is "20.00" GBP owed
    And the output tax for "2027-02" is "8.00" GBP back to the merchant

  Scenario Outline: A card refund carries the tax the merchant's system states, and the merchant stops owing it
    The merchant's system works out the tax inside a refund and states it. The
    core checks it is no more than the subscription has left to give back.

    Given the subscriber pays "<price>" GBP for "<item>" on "2027-01-10", including "<tax>" GBP of "VAT"
    When the card is refunded "<refund>" GBP for "<item>" on "2027-01-20", including "<refund tax>" GBP of "VAT"
    Then the merchant owes "<VAT still owed>" GBP of "VAT"

    Examples:
      | case                         | item              | price  | tax   | refund | refund tax | VAT still owed |
      | half of a damaged box        | coffee-2027-01    | 24.00  | 4.00  | 12.00  | 2.00       | 2.00           |
      | full refund within 14 days   | membership-2027   | 120.00 | 20.00 | 120.00 | 20.00      | 0.00           |

  Scenario: A credit note based on out-of-date figures can't credit more than the membership has left
    Each credit note is its own document. Figures noted before an earlier credit
    note still show the whole membership as creditable. The invoice itself keeps
    count of every credit, so it refuses one that would credit more than it
    charged, or take off more tax than it was charged, whatever figures the
    credit was based on.

    Given the subscriber pays "100.00" GBP plus "20.00" GBP of "VAT" for "membership-2027" on "2027-01-10"
    And the merchant notes how much of "membership-2027" is left to credit
    And a credit note credits "40.00" GBP of "membership-2027" before tax on "2027-02-01"
    When a credit note credits "100.00" GBP of "membership-2027" before tax on "2027-03-01", using the figures noted earlier
    Then the credit note is refused because "membership-2027" has too little left to credit
    And the merchant owes "12.00" GBP of "VAT"

  Scenario: A pro-rata refund of a tax-inclusive price is credited for exactly the amounts the merchant's system states
    Seven unused months of a 99.00 membership is 57.75 back to the card, 9.63 of
    it tax. The merchant's system works out both figures, and the credit note
    takes them as stated, so it gives back exactly the money refunded. Working
    the tax out from the original invoice instead would give 9.62, a penny out.

    Given the subscriber pays "99.00" GBP for "membership-2027" on "2027-01-10", including "16.50" GBP of "VAT"
    When a credit note credits "57.75" GBP of "membership-2027" on "2027-06-01", including "9.63" GBP of "VAT"
    Then the credit note gives back "57.75" GBP, including "9.63" GBP of "VAT"
