Feature: EventSauce integration smoke test
  Proves the event-sourcing plumbing (aggregate behaviour, EventNames
  inflector, PayloadValues, decorator chain) is wired end-to-end using a
  test fixture aggregate. Domain acceptance lives in the per-context
  features.

  Scenario: The foundation round-trips an event-sourced aggregate
    Given a checkout aggregate with id "checkout-live"
    When I capture "42.00" GBP at epoch second 1750000000
    Then the reconstituted checkout has captured "42.00" GBP
