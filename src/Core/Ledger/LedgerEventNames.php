<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger;

use JoelButcher\Billing\Core\Ledger\Events\AgencyPlacementBooked;
use JoelButcher\Billing\Core\Ledger\Events\AgencyPlacementReversed;
use JoelButcher\Billing\Core\Ledger\Events\TaxPassThroughElected;
use JoelButcher\Billing\Core\Ledger\Events\TaxPassThroughRevoked;

/**
 * The event names of billing's own ledger-side aggregates, agency placements and
 * principal terms, merged into the single class-name inflector through
 * {@see \JoelButcher\Billing\Core\Shared\EventNames}.
 *
 * The four events of the ledger itself (`billing.ledger.*`) are named by the
 * ledger, under billing's prefix: see
 * {@see \JoelButcher\Billing\Infra\Shared\BillingClassNames::map()}.
 *
 * These names are stored with every event, so they are permanent: a PHP class may
 * be renamed, but its serialized name never changes.
 */
final class LedgerEventNames
{
    /**
     * @var array<class-string, non-empty-string>
     */
    public const array MAP = [
        AgencyPlacementBooked::class => 'billing.agency_placement.booked',
        AgencyPlacementReversed::class => 'billing.agency_placement.reversed',
        TaxPassThroughElected::class => 'billing.principal_terms.tax_pass_through_elected',
        TaxPassThroughRevoked::class => 'billing.principal_terms.tax_pass_through_revoked',
    ];
}
