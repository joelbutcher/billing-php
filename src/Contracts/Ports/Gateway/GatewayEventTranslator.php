<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ports\Gateway;

/**
 * Turns one provider's webhooks into core commands. Implement one per provider: a
 * raw gateway event goes in, zero or more core commands come out.
 *
 * This is the only place a provider's payload shape may appear; the core never sees
 * it. Webhooks are delivered at least once, so a translation must be idempotent by
 * the provider's event id: claim it through {@see \JoelButcher\Billing\Contracts\Ports\IdempotencyGuard}
 * before acting.
 */
interface GatewayEventTranslator
{
    /**
     * @return iterable<object> core command objects, possibly none
     */
    public function translate(RawGatewayEvent $event): iterable;
}
