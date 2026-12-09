<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Process\Fixtures;

use Brick\DateTime\Instant;
use EventSauce\EventSourcing\AggregateRootId;
use EventSauce\EventSourcing\Header;
use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Process\ProcessFacts;
use JoelButcher\Billing\Contracts\Process\ProcessInput;
use JoelButcher\Billing\Contracts\Process\ProcessStateKey;
use JoelButcher\Billing\Contracts\Process\ProcessType;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use JoelButcher\Billing\Core\Shared\Instants;

/**
 * Builds the {@see ProcessInput} a runner would hand a saga: a correlated, tenanted,
 * event-identified message plus the read-side facts resolved for it.
 *
 * Every header a saga depends on is mandatory here for the same reason it is mandatory
 * in production — a test that could omit the event id would be testing a saga that
 * cannot be made idempotent.
 */
final class Delivery
{
    /**
     * The instant every delivery is recorded at unless a test says otherwise. Fixed, so
     * a deadline anchored on the envelope is as reproducible in a test as it is in
     * production.
     */
    public const int DEFAULT_RECORDED_AT = 1_700_000_000;

    public static function of(
        string $processType,
        object $payload,
        string $eventId,
        ?AggregateRootId $stream = null,
        ?string $scope = null,
        ?ProcessFacts $facts = null,
        string $tenant = 'acme',
        string $correlation = 'corr-1',
        ?Instant $recordedAt = null,
        ?string $causation = null,
        ?int $version = null,
    ): ProcessInput {
        $instant = $recordedAt ?? Instant::of(self::DEFAULT_RECORDED_AT);
        $recorded = Instants::toNative($instant);

        $headers = [
            MessageHeaders::TENANT_ID => $tenant,
            MessageHeaders::CORRELATION_ID => $correlation,
            Header::EVENT_ID => $eventId,
            Header::TIME_OF_RECORDING => $recorded->format(Message::TIME_OF_RECORDING_FORMAT),
            Header::TIME_OF_RECORDING_FORMAT => Message::TIME_OF_RECORDING_FORMAT,
        ];

        // Set only when a test is standing in for the runner's causation propagation — the header a
        // saga demands before it will accept a fact as caused by its own command.
        if ($causation !== null) {
            $headers[MessageHeaders::CAUSATION_ID] = $causation;
        }

        // The stream version a repository stamps on every recorded message, set only when a test
        // stands in for it.
        if ($version !== null) {
            $headers[Header::AGGREGATE_ROOT_VERSION] = $version;
        }

        if ($stream !== null) {
            $headers[Header::AGGREGATE_ROOT_ID] = $stream;
        }

        return new ProcessInput(
            new ProcessStateKey(
                ProcessType::fromString($processType),
                TenantId::fromString($tenant),
                CorrelationId::fromString($correlation),
                $scope,
            ),
            new Message($payload, $headers),
            $facts ?? ProcessFacts::none(),
        );
    }
}
