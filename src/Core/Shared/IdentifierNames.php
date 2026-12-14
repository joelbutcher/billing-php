<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Shared;

use JoelButcher\Billing\Contracts\Allocation\AllocationId;
use JoelButcher\Billing\Contracts\CustomerBalance\CustomerBalanceId;
use JoelButcher\Billing\Contracts\Financing\LenderAdvanceId;
use JoelButcher\Billing\Contracts\Financing\LenderStatementId;
use JoelButcher\Billing\Contracts\Ledger\AgencyPlacementId;
use JoelButcher\Billing\Contracts\Ledger\LedgerId;
use JoelButcher\Billing\Contracts\Ledger\PrincipalTermsId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Contracts\Settlement\SettlementId;

/**
 * The stored name of each aggregate-root id type.
 *
 * An EventSauce message serializer writes the id's type next to every aggregate-root id, and
 * reads it back to rebuild the id on replay. These are the names it writes, so they are storage
 * identifiers like event names: renaming or moving an id class must never change them, and
 * changing a name here would leave every stored message carrying the old one unreadable.
 *
 * You rarely need this map on its own.
 * {@see \JoelButcher\Billing\Infra\Shared\BillingClassNames::inflector()} merges it with
 * the event names and the aggregate-root names into the one inflector a serializer needs.
 */
final class IdentifierNames
{
    /**
     * @var array<class-string, non-empty-string>
     */
    public const array MAP = [
        OrderId::class => 'billing.order_id',
        PaymentId::class => 'billing.payment_id',
        RefundId::class => 'billing.refund_id',
        AllocationId::class => 'billing.allocation_id',
        CustomerBalanceId::class => 'billing.customer_balance_id',
        LedgerId::class => 'billing.ledger_id',
        LenderAdvanceId::class => 'billing.lender_advance_id',
        SettlementId::class => 'billing.settlement_id',
        LenderStatementId::class => 'billing.lender_statement_id',
        AgencyPlacementId::class => 'billing.agency_placement_id',
        PrincipalTermsId::class => 'billing.principal_terms_id',
    ];
}
