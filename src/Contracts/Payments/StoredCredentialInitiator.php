<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Payments;

/**
 * Who set a stored-credential transaction in motion — the distinction the card
 * schemes call CIT versus MIT, and the one that decides which rules apply.
 *
 * Backing values are permanent wire identifiers: they are stored inside
 * `billing.payment.initiated`.
 */
enum StoredCredentialInitiator: string
{
    /**
     * The cardholder was there. Either the initial transaction that agreed the
     * credential could be stored, or a later card-on-file checkout they came back to
     * make themselves.
     */
    case Customer = 'customer';

    /**
     * The merchant charged a credential the cardholder agreed to earlier, with nobody
     * present — a subscription renewal, an instalment, an unscheduled top-up. Always a
     * *subsequent* use by definition, which is why it must name the initial transaction
     * it was agreed in: without that chain the scheme declines it or strips the
     * liability shift.
     */
    case Merchant = 'merchant';
}
