<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

/**
 * Who pays a tax code collected on an agency placement over to the tax
 * authority, which decides the account the placement credits it to.
 *
 * Each value is stored with every placement that routes a code to the
 * principal, so the values are permanent wire identifiers.
 */
enum TaxSettlement: string
{
    /** The agent pays the tax to the authority: it is owed on `tax_liability:{code}`. */
    case Agent = 'agent';

    /**
     * The principal pays the tax to the authority: the agent owes what it collected
     * to the principal, on `principal_tax_creditor:{principal}`, and pays it over
     * with the principal's share.
     */
    case Principal = 'principal';
}
