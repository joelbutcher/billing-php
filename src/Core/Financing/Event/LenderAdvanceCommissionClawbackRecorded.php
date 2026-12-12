<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Financing\Event;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use EventSauce\EventSourcing\Serialization\SerializablePayload;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Core\Financing\LenderAdvancePayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use Psl\Type;

/**
 * The lender took back {@see $amount} of the commission it paid. Yields a
 * `commission_clawback` {@see \JoelButcher\Billing\Contracts\Ledger\Transaction}
 * identified by {@see $transactionId}. It moves no money for the orders the advance
 * paid for. Serialized name: `billing.lender_advance.commission_clawback_recorded`.
 */
final class LenderAdvanceCommissionClawbackRecorded implements SerializablePayload
{
    public function __construct(
        public readonly TransactionId $transactionId,
        public readonly Money $amount,
        public readonly ExternalRef $clawbackRef,
        public readonly Instant $recordedAt,
    ) {}

    /**
     * @return array{
     *     transaction_id: non-empty-string,
     *     amount: array{amount: non-empty-string, currency: non-empty-string},
     *     clawback_ref: array{provider: non-empty-string, type: string, id: string},
     *     recorded_at: array{second: int, nano: int},
     * }
     */
    public function toPayload(): array
    {
        return [
            'transaction_id' => $this->transactionId->value,
            'amount' => PayloadValues::money($this->amount),
            'clawback_ref' => LenderAdvancePayloads::externalRef($this->clawbackRef),
            'recorded_at' => PayloadValues::instant($this->recordedAt),
        ];
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new static(
            TransactionId::fromString(Type\non_empty_string()->coerce($payload['transaction_id'] ?? null)),
            PayloadValues::moneyFrom($payload['amount'] ?? null),
            LenderAdvancePayloads::externalRefFrom($payload['clawback_ref'] ?? null),
            PayloadValues::instantFrom($payload['recorded_at'] ?? null),
        );
    }
}
