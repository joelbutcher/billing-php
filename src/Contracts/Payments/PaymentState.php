<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Payments;

enum PaymentState: string
{
    case Initiated = 'initiated';
    case RequiresAction = 'requires_action';
    case Authorized = 'authorized';
    case Submitted = 'submitted';
    case Confirmed = 'confirmed';
    case Captured = 'captured';
    case Failed = 'failed';
    case Voided = 'voided';
    case AuthorizationExpired = 'authorization_expired';
    case Disputed = 'disputed';

    /**
     * The dispute ended against the merchant, or was never contested. Terminal: the reversal
     * stands, so there is no settled state to return to and no transition the attempt will still
     * accept. The one exception is the scheme's dispute fee, which is charged for the dispute
     * having happened rather than as a step in the attempt's lifecycle, and which acquirers
     * commonly debit at resolution rather than at the claim; see
     * {@see \JoelButcher\Billing\Core\Payments\PaymentPolicy::assertDisputeFeeCanBeCharged()}.
     * Distinct from {@see self::Disputed}, which means a dispute is still open.
     */
    case DisputeLost = 'dispute_lost';
}
