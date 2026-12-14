# Class names

Besides the event type, EventSauce writes two more class names into every stored message: the type
of the aggregate-root id, so a serializer can rebuild the id on replay, and the type of the aggregate
root that recorded it. The package ships a permanent name for each. This page lists all 20.

**These names are frozen from `v0.1.0`.** Like event names, they are storage identifiers: once a stream
holds `billing.order`, every future version of the package has to read it back as the same aggregate.
A PHP class may be renamed or moved, but its stored name never changes. See
[Stability](../stability.md) for the full list of what is frozen.

The tables on this page are checked by a test against the shipped maps, so they cannot drift from the
code.

## Wiring the names into EventSauce

You do not map these yourself. `BillingClassNames::inflector()` builds the one inflector that names
every event, id type and aggregate root:

```php
use EventSauce\EventSourcing\Serialization\ConstructingMessageSerializer;
use JoelButcher\Billing\Infra\Shared\BillingClassNames;

$inflector = BillingClassNames::inflector();
$serializer = new ConstructingMessageSerializer($inflector);
```

Pass that one instance to `DefaultHeadersDecorator`, to your message serializer and to every
repository. [Integration § The class-name inflector](../integration.md#the-class-name-inflector)
explains why each needs it, and how to add classes of your own without clashing with these names.

## Aggregate-root id types

Written by a message serializer in the `__aggregate_root_id_type` header. Declared in
`JoelButcher\Billing\Core\Shared\IdentifierNames::MAP`; the classes live under
`JoelButcher\Billing\Contracts`.

| Name | Class | Context |
|---|---|---|
| `billing.order_id` | `OrderId` | Ordering |
| `billing.payment_id` | `PaymentId` | Payments |
| `billing.refund_id` | `RefundId` | Refunds |
| `billing.allocation_id` | `AllocationId` | Allocation |
| `billing.customer_balance_id` | `CustomerBalanceId` | CustomerBalance |
| `billing.ledger_id` | `LedgerId` | Ledger |
| `billing.lender_advance_id` | `LenderAdvanceId` | Financing |
| `billing.settlement_id` | `SettlementId` | Settlement |
| `billing.lender_statement_id` | `LenderStatementId` | Financing |
| `billing.agency_placement_id` | `AgencyPlacementId` | Ledger |
| `billing.principal_terms_id` | `PrincipalTermsId` | Ledger |

## Aggregate roots

Written by `EventSourcedAggregateRootRepository` in the `__aggregate_root_type` header. Declared in
`JoelButcher\Billing\Infra\Shared\AggregateRootNames::MAP`; each class lives under
`JoelButcher\Billing\Infra\{Context}`.

| Name | Class | Context |
|---|---|---|
| `billing.order` | `Order` | Ordering |
| `billing.payment` | `Payment` | Payments |
| `billing.refund` | `Refund` | Refunds |
| `billing.allocation` | `Allocation` | Allocation |
| `billing.customer_balance` | `CustomerBalance` | CustomerBalance |
| `billing.ledger` | `Ledger` | Ledger |
| `billing.lender_advance` | `LenderAdvance` | Financing |
| `billing.lender_statement` | `LenderStatement` | Financing |
| `billing.settlement` | `Settlement` | Settlement |
| `billing.agency_placement` | `AgencyPlacement` | Ledger |
| `billing.principal_terms` | `PrincipalTerms` | Ledger |
