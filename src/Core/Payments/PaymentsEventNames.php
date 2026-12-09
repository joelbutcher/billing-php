<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments;

use JoelButcher\Billing\Core\Payments\Event\MandateReferenceAttached;
use JoelButcher\Billing\Core\Payments\Event\MandateRevoked;
use JoelButcher\Billing\Core\Payments\Event\PaymentActionRequired;
use JoelButcher\Billing\Core\Payments\Event\PaymentAuthorizationExpired;
use JoelButcher\Billing\Core\Payments\Event\PaymentAuthorizationIncremented;
use JoelButcher\Billing\Core\Payments\Event\PaymentAuthorizationReversed;
use JoelButcher\Billing\Core\Payments\Event\PaymentAuthorized;
use JoelButcher\Billing\Core\Payments\Event\PaymentCaptured;
use JoelButcher\Billing\Core\Payments\Event\PaymentCaptureRequested;
use JoelButcher\Billing\Core\Payments\Event\PaymentConfirmed;
use JoelButcher\Billing\Core\Payments\Event\PaymentDisputed;
use JoelButcher\Billing\Core\Payments\Event\PaymentDisputeFeeCharged;
use JoelButcher\Billing\Core\Payments\Event\PaymentDisputeResolved;
use JoelButcher\Billing\Core\Payments\Event\PaymentFailed;
use JoelButcher\Billing\Core\Payments\Event\PaymentInitiated;
use JoelButcher\Billing\Core\Payments\Event\PaymentNetworkTransactionRecorded;
use JoelButcher\Billing\Core\Payments\Event\PaymentSubmitted;
use JoelButcher\Billing\Core\Payments\Event\PaymentVoided;

/**
 * The serialized event names for the Payments context, merged into the EventSauce
 * inflector by {@see \JoelButcher\Billing\Core\Shared\EventNames}.
 *
 * These names are written into stored events, so they are permanent. Renaming a PHP
 * class must never change its name here; to change what an event means, add a new
 * event rather than renaming an old one.
 */
final class PaymentsEventNames
{
    /**
     * @var array<class-string, non-empty-string>
     */
    public const array MAP = [
        PaymentInitiated::class => 'billing.payment.initiated',
        PaymentNetworkTransactionRecorded::class => 'billing.payment.network_transaction_recorded',
        PaymentActionRequired::class => 'billing.payment.action_required',
        PaymentAuthorized::class => 'billing.payment.authorized',
        PaymentAuthorizationIncremented::class => 'billing.payment.authorization_incremented',
        PaymentAuthorizationReversed::class => 'billing.payment.authorization_reversed',
        PaymentCaptureRequested::class => 'billing.payment.capture_requested',
        PaymentCaptured::class => 'billing.payment.captured',
        PaymentSubmitted::class => 'billing.payment.submitted',
        PaymentConfirmed::class => 'billing.payment.confirmed',
        PaymentFailed::class => 'billing.payment.failed',
        PaymentVoided::class => 'billing.payment.voided',
        PaymentAuthorizationExpired::class => 'billing.payment.authorization_expired',
        PaymentDisputed::class => 'billing.payment.disputed',
        PaymentDisputeResolved::class => 'billing.payment.dispute_resolved',
        PaymentDisputeFeeCharged::class => 'billing.payment.dispute_fee_charged',
        MandateReferenceAttached::class => 'billing.payment.mandate_reference_attached',
        MandateRevoked::class => 'billing.payment.mandate_revoked',
    ];
}
