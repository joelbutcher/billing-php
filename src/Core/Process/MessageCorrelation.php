<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Process;

use EventSauce\EventSourcing\Message;
use JoelButcher\Billing\Contracts\Process\ProcessStateKey;
use JoelButcher\Billing\Contracts\Process\ProcessType;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use LogicException;

/**
 * Builds the {@see ProcessStateKey} a message belongs to, from its headers alone.
 *
 * Correlation is always read from headers, never from a payload field, and always together with
 * `tenant_id`, so one tenant's message can never load another tenant's process. Use this rather
 * than constructing a key by hand: a missing header is broken wiring, and it throws naming the
 * header rather than correlating the message to the wrong instance.
 *
 * ```php
 * $key = MessageCorrelation::keyFor(OrderSettlementProcess::type(), $message);
 * ```
 */
final class MessageCorrelation
{
    /**
     * @param non-empty-string $correlationHeader the header identifying the workflow; a process that
     *                                            joins on a different header names it explicitly
     *
     * @throws LogicException when `tenant_id` or the correlation header is missing or empty
     */
    public static function keyFor(
        ProcessType $type,
        Message $message,
        string $correlationHeader = MessageHeaders::CORRELATION_ID,
    ): ProcessStateKey {
        return new ProcessStateKey(
            $type,
            TenantId::fromString(self::require($message, MessageHeaders::TENANT_ID)),
            CorrelationId::fromString(self::require($message, $correlationHeader)),
        );
    }

    /**
     * @param non-empty-string $header
     *
     * @return non-empty-string
     */
    private static function require(Message $message, string $header): string
    {
        $value = $message->header($header);

        if (!is_string($value) || $value === '') {
            throw new LogicException(
                "A process cannot be correlated: message header \"{$header}\" must be a non-empty string.",
            );
        }

        return $value;
    }
}
