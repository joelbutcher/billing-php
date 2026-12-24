<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger;

use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionType;
use JoelButcher\Billing\Contracts\Ledger\UnsupportedTransactionType;
use JoelButcher\Billing\Core\Ordering\OrderingPayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use JoelButcher\Ledger\Contracts\Transaction as LedgerTransaction;
use JoelButcher\Ledger\Contracts\TransactionCodec;
use JoelButcher\Ledger\Contracts\TransactionId;
use JoelButcher\Ledger\Contracts\TransactionType as LedgerTransactionType;
use Psl\Type;

/**
 * Stores billing's {@see Transaction} facts in the shape billing has stored since
 * its first release, so `billing.ledger.transaction_recorded` reads and writes the
 * same bytes now that the ledger records it:
 *
 * `{"id", "type", "money", "external_ref", "provenance", "occurred_at", "taxes"?}`
 *
 * in that order. `external_ref` sits between `money` and `provenance`, and
 * `taxes` is written only when the fact carries a breakdown, in the shape the
 * order events store ({@see OrderingPayloads::taxBreakdown()}). A stored payload
 * with no `taxes` key decodes to no breakdown.
 *
 * {@see BillingTransactionTypes} registers it for billing's own types, and
 * {@see TransactionTypeNames::register()} for yours, so every fact billing
 * records is stored the same way. The settlement and lender-statement events that
 * embed a fact use it too, through {@see LedgerPayload::transaction()}.
 */
final readonly class BillingTransactionCodec implements TransactionCodec
{
    public function supports(LedgerTransaction $transaction): bool
    {
        return $transaction instanceof Transaction;
    }

    /**
     * @param non-empty-string $wireName
     *
     * @return array{
     *     id: non-empty-string,
     *     type: non-empty-string,
     *     money: array{amount: non-empty-string, currency: non-empty-string},
     *     external_ref: array{provider: non-empty-string, type: string, id: string},
     *     provenance: array{type: non-empty-string, reference: non-empty-string},
     *     occurred_at: array{second: int, nano: int},
     *     taxes?: list<array{
     *         code: non-empty-string,
     *         amount: array{amount: non-empty-string, currency: non-empty-string},
     *     }>,
     * }
     *
     * @throws UnsupportedTransactionType when the fact is not billing's {@see Transaction} (programmer error)
     */
    public function encode(LedgerTransaction $transaction, string $wireName): array
    {
        if (!$transaction instanceof Transaction) {
            throw UnsupportedTransactionType::codecRefuses(
                self::class,
                $wireName,
                'it does not support ' . $transaction::class,
            );
        }

        $payload = [
            'id' => $transaction->id->value,
            'type' => $wireName,
            'money' => PayloadValues::money($transaction->money),
            'external_ref' => LedgerPayload::externalRef($transaction->externalRef),
            'provenance' => LedgerPayload::provenance($transaction->provenance),
            'occurred_at' => PayloadValues::instant($transaction->occurredAt),
        ];

        if ($transaction->taxes !== []) {
            $payload['taxes'] = OrderingPayloads::taxBreakdown($transaction->taxes);
        }

        return $payload;
    }

    /**
     * @param array<array-key, mixed> $payload
     *
     * @throws UnsupportedTransactionType when the type is not billing's {@see TransactionType}, so a billing
     *     fact cannot carry it (programmer error)
     */
    public function decode(array $payload, LedgerTransactionType $type): Transaction
    {
        if (!$type instanceof TransactionType) {
            throw UnsupportedTransactionType::notABillingType($type::class, $type->wireName());
        }

        return new Transaction(
            TransactionId::fromString(Type\non_empty_string()->coerce($payload['id'] ?? null)),
            $type,
            PayloadValues::moneyFrom($payload['money'] ?? null),
            LedgerPayload::externalRefFrom($payload['external_ref'] ?? null),
            LedgerPayload::provenanceFrom($payload['provenance'] ?? null),
            PayloadValues::instantFrom($payload['occurred_at'] ?? null),
            OrderingPayloads::taxBreakdownFrom($payload['taxes'] ?? []),
        );
    }
}
