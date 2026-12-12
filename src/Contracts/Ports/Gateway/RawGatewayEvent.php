<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ports\Gateway;

use Brick\DateTime\Instant;
use JoelButcher\Billing\Contracts\Shared\Provider;

/**
 * A signature-verified webhook, or lender notification, exactly as the adapter
 * received it. The provider's {@see GatewayEventTranslator} turns it into core
 * commands. Verify the signature before building one: this type trusts its payload.
 * The {@see $eventId} is the provider's own event id and is what makes translation
 * idempotent.
 */
final readonly class RawGatewayEvent
{
    /**
     * @param non-empty-string $eventId provider-issued unique event id (idempotency key source)
     * @param non-empty-string $type provider-native event type string
     * @param array<array-key, mixed> $payload decoded provider payload, untranslated
     */
    public function __construct(
        public Provider $provider,
        public string $eventId,
        public string $type,
        public array $payload,
        public Instant $receivedAt,
    ) {}
}
