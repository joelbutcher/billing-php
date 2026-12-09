<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Infra\Shared;

use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageDecorator;
use JoelButcher\Billing\Contracts\Ports\OrderCorrelations;
use JoelButcher\Billing\Contracts\Shared\CorrelationId;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceAppliedToOrder;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallRecorded;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallReleased;
use JoelButcher\Billing\Core\CustomerBalance\Event\BalanceShortfallWrittenOff;
use Throwable;

/**
 * Stamps every fact a customer balance records about an order's shortfall claim with that
 * order's `correlation_id`: the claim itself, its release, and each `billing.balance.applied_to_order`
 * that settles it.
 *
 * A balance that settles shortfalls from credit pays an order's claim inside whatever unit of
 * work credited it, usually a top-up's, so a correlation decorator that stamps one id per unit
 * of work would send the settlement to the top-up's workflow, where no saga allocates it.
 * Compose this one after your own correlation decorator in the balance repository's chain: it
 * overrides the header only on those facts, and leaves every other message as it found it.
 * When the port does not know the order, or fails to answer, the fact keeps the header it
 * already has.
 */
final readonly class ShortfallCorrelationMessageDecorator implements MessageDecorator
{
    public function __construct(
        private OrderCorrelations $orders,
    ) {}

    public function decorate(Message $message): Message
    {
        $payload = $message->payload();

        $belongsToOrder =
            $payload instanceof BalanceAppliedToOrder && $payload->settlesShortfall
            || $payload instanceof BalanceShortfallRecorded
            || $payload instanceof BalanceShortfallReleased
            || $payload instanceof BalanceShortfallWrittenOff;

        if (!$belongsToOrder) {
            return $message;
        }

        try {
            $correlation = $this->orders->correlationOf($payload->orderId);
        } catch (Throwable) {
            // The fact is stored in the same write as the credit that made it, so a failed
            // lookup must not lose the credit. It keeps the header it has, as for an unknown order.
            return $message;
        }

        return $correlation->mapOr($message, static fn(CorrelationId $correlation): Message => $message->withHeader(
            MessageHeaders::CORRELATION_ID,
            $correlation->toString(),
        ));
    }
}
