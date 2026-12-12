<?php

declare(strict_types=1);

/*
 * Example 6: translate a provider's webhooks, and survive redelivery.
 *
 * A GatewayAck only says the provider accepted an instruction. The outcome arrives later, as a
 * webhook in the provider's own shape. A GatewayEventTranslator (examples/support/
 * AcmeEventTranslator.php) turns it into core commands, and is the only code that ever sees
 * that shape.
 *
 * Providers deliver webhooks at least once, so this example delivers the same one twice and
 * shows two independent layers of protection:
 *
 * - the translator claims the provider's event id through the IdempotencyGuard port, so a
 *   redelivered webhook produces no commands at all;
 * - the payment aggregate remembers the gateway event ids it has processed, so even a command
 *   that slips past the guard (two workers racing, a guard that lost its data) records nothing
 *   the second time.
 *
 *     php examples/06-webhook-translation.php
 */

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\RawGatewayEvent;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Payments\Command\CapturePayment;
use JoelButcher\Billing\Core\Payments\Command\FailPayment;
use JoelButcher\Billing\Core\Payments\Command\InitiatePayment;
use JoelButcher\Billing\Examples\Support\AcmeEventTranslator;
use JoelButcher\Billing\Examples\Support\InMemoryBilling;
use JoelButcher\Billing\Infra\Payments\Payment;
use JoelButcher\Billing\Testing\InMemory\InMemoryIdempotencyGuard;
use Psl\Iter;

use function JoelButcher\Billing\Examples\Support\print_when_run_directly;
use function Superscript\Monads\Option\None;

require_once __DIR__ . '/support/bootstrap.php';
require_once __DIR__ . '/support/AcmeEventTranslator.php';

$billing = new InMemoryBilling();
$payments = $billing->payments();
$acme = Provider::fromString('acme');

$paymentId = PaymentId::fromString('pay-1');
$payments->persist(Payment::initiate(
    new InitiatePayment($paymentId, MethodFamily::Instant, Money::of('60.00', 'GBP'), $acme, None(), None()),
));

/**
 * Your webhook endpoint, after it has verified the signature: translate, then apply each
 * command to the aggregate it is addressed to.
 *
 * @return int how many commands the webhook produced
 */
$receive = static function (AcmeEventTranslator $translator, RawGatewayEvent $webhook) use ($payments): int {
    $applied = 0;

    foreach ($translator->translate($webhook) as $addressed) {
        assert($addressed->target instanceof PaymentId, 'acme webhooks only ever address payments');

        $payment = $payments->retrieve($addressed->target);
        $command = $addressed->command;

        match (true) {
            $command instanceof CapturePayment => $payment->capture(
                $command->amount,
                $command->reference,
                $command->gatewayEventId,
                $command->occurredAt,
            ),
            $command instanceof FailPayment => $payment->fail($command->error, $command->gatewayEventId),
            default => throw new LogicException('Unhandled command ' . $command::class),
        };

        $payments->persist($payment);
        ++$applied;
    }

    return $applied;
};

$translator = new AcmeEventTranslator(new InMemoryIdempotencyGuard());

$succeeded = new RawGatewayEvent(
    provider: $acme,
    eventId: 'evt_acme_0001',
    type: 'charge.succeeded',
    payload: [
        'charge_id' => 'ch_1',
        'payment_id' => 'pay-1',
        'amount_minor' => 6000,
        'currency' => 'GBP',
        'created' => InMemoryBilling::START,
        'livemode' => false,
    ],
    receivedAt: $billing->clock->instant(),
);

// First delivery: one command, one capture.
$firstDelivery = $receive($translator, $succeeded);

// The provider sends it again. The translator has already claimed this event id.
$redelivery = $receive($translator, $succeeded);

// A type the package does not model.
$ignored = $receive(
    $translator,
    new RawGatewayEvent(
        $acme,
        'evt_acme_0002',
        'customer.updated',
        ['customer' => 'cus_acme_9'],
        $billing->clock->instant(),
    ),
);

// Suppose the guard had lost its memory, or a second worker raced the first: a translator with
// an empty guard lets the same webhook through again. The payment itself has already processed
// gateway event evt_acme_0001, so the capture is a no-op.
$eventsBefore = Iter\count($billing->log->all());
$slippedPastTheGuard = $receive(new AcmeEventTranslator(new InMemoryIdempotencyGuard()), $succeeded);
$eventsRecordedBySlippedCommand = Iter\count($billing->log->all()) - $eventsBefore;

$payment = $payments->retrieve($paymentId);

$summary = [
    'first_delivery_commands' => $firstDelivery,
    'redelivery_commands' => $redelivery,
    'unmodelled_type_commands' => $ignored,
    'past_a_forgetful_guard_commands' => $slippedPastTheGuard,
    'events_recorded_by_that_command' => $eventsRecordedBySlippedCommand,
    'payment_state' => $payment->state()->value,
    'captured_total' => (string) $payment->capturedTotal(),
    'events' => $billing->log->eventTypes(),
];

print_when_run_directly(__FILE__, $summary);

return $summary;
