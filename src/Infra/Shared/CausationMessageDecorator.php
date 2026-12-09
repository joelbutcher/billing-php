<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Infra\Shared;

use EventSauce\EventSourcing\Message;
use EventSauce\EventSourcing\MessageDecorator;
use JoelButcher\Billing\Contracts\Shared\MessageHeaders;

/**
 * Stamps {@see MessageHeaders::CAUSATION_ID} onto the messages an aggregate
 * records while a caused command is being applied, reading the current cause from
 * the shared {@see CausationContext}. This is the framework-agnostic half of the
 * causation contract a saga demands
 * ({@see \JoelButcher\Billing\Contracts\Process\AddressedCommand::causedBy()}):
 * the saga mints and validates the identity, this transports it, so a returning
 * `billing.allocation.reversed` / `billing.allocation.recorded` fact carries the id of the
 * command that caused it.
 *
 * Compose after EventSauce's DefaultHeadersDecorator (and alongside
 * {@see TenantMessageDecorator}) in the repository's MessageDecoratorChain. A
 * message recorded outside any cause, or one already carrying a causation, is
 * left untouched — the header is added exactly once, by whoever first has a cause.
 */
final readonly class CausationMessageDecorator implements MessageDecorator
{
    public function __construct(
        private CausationContext $context,
    ) {}

    public function decorate(Message $message): Message
    {
        if ($message->header(MessageHeaders::CAUSATION_ID) !== null) {
            return $message;
        }

        return $this->context->current()->mapOrElse(
            static fn(): Message => $message,
            static fn(string $causation): Message => $message->withHeader(MessageHeaders::CAUSATION_ID, $causation),
        );
    }
}
