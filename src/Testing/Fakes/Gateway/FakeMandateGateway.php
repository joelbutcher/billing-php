<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Testing\Fakes\Gateway;

use JoelButcher\Billing\Contracts\Ports\Gateway\CollectionRequest;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayAck;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Ports\Gateway\RawGatewayEvent;
use JoelButcher\Billing\Contracts\Ports\Gateway\SupportsMandates;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use Superscript\Monads\Result\Result;

/**
 * A {@see SupportsMandates} fake. Collection is asynchronous, so {@see self::collect()}
 * only acks "submitted to the scheme" (or declines when configured); the eventual
 * confirmation or failure is simulated as a {@see RawGatewayEvent} via the scheme
 * helpers, exactly the shape a real webhook would carry into the translator.
 */
final class FakeMandateGateway extends RecordingGateway implements SupportsMandates
{
    /** @var list<CollectionRequest> */
    private array $collections = [];

    /**
     * @return Result<GatewayAck, GatewayError>
     */
    public function collect(CollectionRequest $request): Result
    {
        $this->collections[] = $request;

        return $this->settle('collection');
    }

    /**
     * @return list<CollectionRequest>
     */
    public function collections(): array
    {
        return $this->collections;
    }

    /**
     * The webhook a scheme sends when a submitted collection clears.
     *
     * @param non-empty-string $eventId provider event id — the idempotency source
     */
    public function schemeConfirmation(ExternalRef $collection, string $eventId): RawGatewayEvent
    {
        return new RawGatewayEvent(
            $this->provider(),
            $eventId,
            'collection.confirmed',
            ['collection' => $collection->id, 'status' => 'confirmed'],
            $this->acknowledgedAt(),
        );
    }

    /**
     * The webhook a scheme sends when a submitted collection fails.
     *
     * @param non-empty-string $eventId provider event id — the idempotency source
     * @param non-empty-string $reason provider-native failure reason
     */
    public function schemeFailure(
        ExternalRef $collection,
        string $eventId,
        string $reason = 'insufficient_funds',
    ): RawGatewayEvent {
        return new RawGatewayEvent(
            $this->provider(),
            $eventId,
            'collection.failed',
            ['collection' => $collection->id, 'status' => 'failed', 'reason' => $reason],
            $this->acknowledgedAt(),
        );
    }
}
