<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Infra\Shared;

use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageDecorator;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;
use JoelButcher\Billing\Contracts\Shared\TenantId;
use LogicException;

/**
 * Stamps the {@see MessageHeaders::TENANT_ID} header onto every message an
 * aggregate records. Compose it into each repository's `MessageDecoratorChain`
 * with the tenant the current unit of work belongs to; a single-tenant consumer
 * passes {@see TenantId::single()}.
 *
 * Tenancy rides only in this header, never in aggregate state or an event
 * payload, so there is one source of truth for it. A message that already carries
 * a different tenant is broken wiring, and this decorator throws a
 * `LogicException` rather than choose between the two.
 */
final readonly class TenantMessageDecorator implements MessageDecorator
{
    public function __construct(
        private TenantId $tenant,
    ) {}

    public function decorate(Message $message): Message
    {
        $existing = $message->header(MessageHeaders::TENANT_ID);

        if ($existing === null) {
            return $message->withHeader(MessageHeaders::TENANT_ID, $this->tenant->toString());
        }

        if ($existing !== $this->tenant->toString()) {
            throw new LogicException(
                'A message already scoped to another tenant cannot be recorded through this decorator.',
            );
        }

        return $message;
    }
}
