<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ledger;

/**
 * Which context produced a {@see Transaction} fact. Backing values are permanent
 * wire identifiers stored in the transaction payload, so a case may be added but
 * never renamed.
 */
enum ProvenanceType: string
{
    case Payment = 'payment';
    case Refund = 'refund';
    case Settlement = 'settlement';
    case CustomerBalance = 'customer_balance';
    case Manual = 'manual';
    case LenderAdvance = 'lender_advance';
    case LenderStatement = 'lender_statement';
}
