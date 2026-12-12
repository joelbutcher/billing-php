<?php

declare(strict_types=1);

/*
 * A webhook translator for "acme", a fictional card provider.
 *
 * One translator per provider is the only place a provider's payload shape may appear. Raw,
 * signature-verified webhook in; zero or more core commands out. Everything after this point
 * speaks the package's language only.
 */

namespace JoelButcher\Billing\Examples\Support;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Payments\PaymentId;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayEventTranslator;
use JoelButcher\Billing\Contracts\Ports\Gateway\RawGatewayEvent;
use JoelButcher\Billing\Contracts\Ports\IdempotencyGuard;
use JoelButcher\Billing\Contracts\Process\AddressedCommand;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\IdempotencyKey;
use JoelButcher\Billing\Core\Payments\Command\CapturePayment;
use JoelButcher\Billing\Core\Payments\Command\FailPayment;
use Psl\Type;
use Superscript\Monads\Option\Some;

final readonly class AcmeEventTranslator implements GatewayEventTranslator
{
    public function __construct(
        private IdempotencyGuard $guard,
    ) {}

    /**
     * Each command comes back addressed to the payment it is for, so one command handler can
     * apply translated webhooks and saga effects alike. Acme echoes back the payment id sent
     * as metadata with the charge; your provider will have its own way to correlate.
     *
     * @return iterable<AddressedCommand>
     */
    public function translate(RawGatewayEvent $event): iterable
    {
        // Read the payload first. A payload this code cannot parse throws here, before the
        // event id is claimed, so the provider's redelivery can still be processed once the
        // parsing is fixed.
        $commands = match ($event->type) {
            'charge.succeeded' => [$this->captured($event)],
            'charge.failed' => [$this->failed($event)],
            // Most webhook types are things the package does not model. Ignoring them is
            // correct, not an error.
            default => [],
        };

        // Providers redeliver webhooks; that is normal, not a fault. Claim the provider's event
        // id before anything acts on it, and a redelivery produces nothing. In production,
        // claim inside the same transaction that applies the commands.
        if (!$this->guard->claim(IdempotencyKey::fromString("{$event->provider->value}:{$event->eventId}"))) {
            return [];
        }

        return $commands;
    }

    private function captured(RawGatewayEvent $event): AddressedCommand
    {
        // Parse only the fields you use, and fail loudly on a payload that is not what the
        // provider documents.
        $payload = $event->payload;
        $paymentId = Type\non_empty_string()->coerce($payload['payment_id'] ?? null);
        $chargeId = Type\non_empty_string()->coerce($payload['charge_id'] ?? null);
        $amountMinor = Type\int()->coerce($payload['amount_minor'] ?? null);
        $currency = Type\non_empty_string()->coerce($payload['currency'] ?? null);
        $created = Type\int()->coerce($payload['created'] ?? null);

        return AddressedCommand::of(
            PaymentId::fromString($paymentId),
            new CapturePayment(
                Money::ofMinor($amountMinor, $currency),
                new ExternalRef($event->provider, 'charge', $chargeId),
                // The aggregate deduplicates on this too, so pass the provider's id through rather
                // than minting one.
                $event->eventId,
                Instant::of($created),
            ),
        );
    }

    private function failed(RawGatewayEvent $event): AddressedCommand
    {
        $payload = $event->payload;
        $paymentId = Type\non_empty_string()->coerce($payload['payment_id'] ?? null);
        $code = Type\non_empty_string()->coerce($payload['failure_code'] ?? null);
        $message = Type\string()->coerce($payload['failure_message'] ?? null);

        return AddressedCommand::of(
            PaymentId::fromString($paymentId),
            new FailPayment(
                new GatewayError($event->provider, $code, $message, false, new Some($code)),
                $event->eventId,
            ),
        );
    }
}
