<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Payments\Event;

use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Payments\AuthorizationTerms;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Core\Payments\PaymentsPayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;

/**
 * An authorization hold was placed (auth/capture family).
 *
 * The authorized amount and the {@see AuthorizationTerms} together fix what may be
 * drawn from it: the ceiling is the amount plus the terms' overcapture allowance, and
 * the terms also say whether the residual hold survives a partial capture at all. The
 * terms are recorded rather than assumed because they belong to the acquirer and the
 * programme, and only an adapter knows them — see {@see AuthorizationTerms}.
 */
final class PaymentAuthorized implements SerializablePayload
{
    public function __construct(
        public readonly Money $authorizedAmount,
        public readonly AuthorizationTerms $terms,
        public readonly ExternalRef $authorization,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'authorized_amount' => PayloadValues::money($this->authorizedAmount),
            'terms' => PaymentsPayloads::authorizationTerms($this->terms),
            'authorization' => PaymentsPayloads::externalRef($this->authorization),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            PayloadValues::moneyFrom($payload['authorized_amount'] ?? null),
            PaymentsPayloads::authorizationTermsFrom($payload['terms'] ?? null),
            PaymentsPayloads::externalRefFrom($payload['authorization'] ?? null),
        );
    }
}
