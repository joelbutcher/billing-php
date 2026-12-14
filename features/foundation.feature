Feature: Saving and reloading a record of events
  A quick check that the storage under every other feature works. Each record
  is saved as the list of things that happened to it and rebuilt from that
  list when it is loaded. This uses a test-only checkout. The business rules
  are covered in the other features.

  Scenario: A checkout that is saved and loaded again still shows what it captured
    Given a new checkout "checkout-live"
    When the checkout captures "42.00" GBP on "2025-06-15" at "15:06:40" UTC
    And the checkout is saved
    Then loading the checkout again shows "42.00" GBP captured
