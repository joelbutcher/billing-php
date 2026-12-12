<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ports\Gateway;

use Brick\DateTime\LocalDate;
use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\IdempotencyKey;
use Superscript\Monads\Option\Option;

/**
 * Instruction to collect against a direct-debit mandate through
 * {@see SupportsMandates::collect()}. The ack means only that the collection was
 * submitted to the scheme; confirmation or a late failure arrives by webhook, often
 * days later.
 */
final readonly class CollectionRequest
{
    /**
     * @param ExternalRef $mandate the gateway mandate token — never raw bank details
     * @param Option<LocalDate> $chargeDate requested collection date, when the scheme allows choosing
     * @param Option<non-empty-string> $description statement/descriptor text
     */
    public function __construct(
        public Money $amount,
        public ExternalRef $mandate,
        public Option $chargeDate,
        public Option $description,
        public IdempotencyKey $idempotencyKey,
    ) {}
}
