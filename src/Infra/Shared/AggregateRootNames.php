<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Infra\Shared;

use JoelButcher\Billing\Infra\Allocation\Allocation;
use JoelButcher\Billing\Infra\CustomerBalance\CustomerBalance;
use JoelButcher\Billing\Infra\Financing\LenderAdvance;
use JoelButcher\Billing\Infra\Financing\LenderStatement;
use JoelButcher\Billing\Infra\Ledger\AgencyPlacement;
use JoelButcher\Billing\Infra\Ledger\Ledger;
use JoelButcher\Billing\Infra\Ledger\PrincipalTerms;
use JoelButcher\Billing\Infra\Ordering\Order;
use JoelButcher\Billing\Infra\Payments\Payment;
use JoelButcher\Billing\Infra\Refunds\Refund;
use JoelButcher\Billing\Infra\Settlement\Settlement;

/**
 * The stored name of each aggregate root.
 *
 * EventSauce's `EventSourcedAggregateRootRepository` writes the aggregate type into every message
 * it records, in the `__aggregate_root_type` header. These are the names it writes, so they are
 * storage identifiers like event names: renaming or moving an aggregate-root class must never
 * change them, and a name here never changes once released.
 *
 * You rarely need this map on its own. {@see BillingClassNames::inflector()} merges it with the
 * event names and the id names into the one inflector a repository needs.
 */
final class AggregateRootNames
{
    /**
     * @var array<class-string, non-empty-string>
     */
    public const array MAP = [
        Order::class => 'billing.order',
        Payment::class => 'billing.payment',
        Refund::class => 'billing.refund',
        Allocation::class => 'billing.allocation',
        CustomerBalance::class => 'billing.customer_balance',
        Ledger::class => 'billing.ledger',
        LenderAdvance::class => 'billing.lender_advance',
        LenderStatement::class => 'billing.lender_statement',
        Settlement::class => 'billing.settlement',
        AgencyPlacement::class => 'billing.agency_placement',
        PrincipalTerms::class => 'billing.principal_terms',
    ];
}
