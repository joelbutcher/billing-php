<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger;

use JoelButcher\Billing\Core\Ledger\Events\AccountingPeriodClosed;
use JoelButcher\Billing\Core\Ledger\Events\AccountOpened;
use JoelButcher\Billing\Core\Ledger\Events\AgencyPlacementBooked;
use JoelButcher\Billing\Core\Ledger\Events\AgencyPlacementReversed;
use JoelButcher\Billing\Core\Ledger\Events\JournalEntryPosted;
use JoelButcher\Billing\Core\Ledger\Events\TaxPassThroughElected;
use JoelButcher\Billing\Core\Ledger\Events\TaxPassThroughRevoked;
use JoelButcher\Billing\Core\Ledger\Events\TransactionRecorded;

/**
 * The Ledger context's explicit event-name map, merged into the single
 * class-name inflector through {@see \JoelButcher\Billing\Core\Shared\EventNames}.
 *
 * These names are stored with every ledger event, so they are permanent: a PHP
 * class may be renamed, but its serialized name never changes.
 */
final class LedgerEventNames
{
    /**
     * @var array<class-string, non-empty-string>
     */
    public const array MAP = [
        TransactionRecorded::class => 'billing.ledger.transaction_recorded',
        AccountOpened::class => 'billing.ledger.account_opened',
        JournalEntryPosted::class => 'billing.ledger.journal_entry_posted',
        AccountingPeriodClosed::class => 'billing.ledger.accounting_period_closed',
        AgencyPlacementBooked::class => 'billing.agency_placement.booked',
        AgencyPlacementReversed::class => 'billing.agency_placement.reversed',
        TaxPassThroughElected::class => 'billing.principal_terms.tax_pass_through_elected',
        TaxPassThroughRevoked::class => 'billing.principal_terms.tax_pass_through_revoked',
    ];
}
