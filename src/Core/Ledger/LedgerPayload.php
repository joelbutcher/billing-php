<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger;

use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\TaxSettlement;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\UnsupportedTransactionType;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use JoelButcher\Ledger\Contracts\Provenance;
use JoelButcher\Ledger\Core\LedgerPayload as LedgerPayloads;
use Psl\Type;
use Psl\Vec;

/**
 * The wire shapes billing adds to the ledger's own: transaction facts, external
 * references, provenance and agency tax routing inside event payloads. The
 * journal, account and period shapes belong to the ledger
 * ({@see LedgerPayloads}), and `Money` and `Instant` to {@see PayloadValues}.
 *
 * The shapes are written into stored events, so they are permanent, and one
 * encoding per type is what keeps history readable.
 */
final class LedgerPayload
{
    /**
     * @return array{provider: non-empty-string, type: string, id: string}
     */
    public static function externalRef(ExternalRef $ref): array
    {
        return ['provider' => $ref->provider->value, 'type' => $ref->type, 'id' => $ref->id];
    }

    public static function externalRefFrom(mixed $payload): ExternalRef
    {
        $data = self::fields($payload);

        return new ExternalRef(
            Provider::fromString(Type\non_empty_string()->coerce($data['provider'] ?? null)),
            Type\string()->coerce($data['type'] ?? null),
            Type\string()->coerce($data['id'] ?? null),
        );
    }

    /**
     * @return array{type: non-empty-string, reference: non-empty-string}
     */
    public static function provenance(Provenance $provenance): array
    {
        return LedgerPayloads::provenance($provenance);
    }

    /**
     * Reads {@see provenance()} back. The ledger accepts any lower_snake_case kind;
     * billing reads only its own {@see ProvenanceType} values, as it always has, so
     * a stored kind billing never wrote fails to decode rather than replaying as a
     * fact no billing context produced.
     *
     * @throws \ValueError when the stored kind is not a {@see ProvenanceType} value
     */
    public static function provenanceFrom(mixed $payload): Provenance
    {
        $provenance = LedgerPayloads::provenanceFrom($payload);

        return new Provenance(ProvenanceType::from($provenance->type), $provenance->reference);
    }

    /**
     * A transaction fact in the shape billing stores it, inside
     * `billing.ledger.transaction_recorded` and the events that embed a fact
     * (`billing.settlement.fee_recorded`, `billing.settlement.payout_recorded`,
     * `billing.lender_statement.net_recorded`). {@see BillingTransactionCodec}
     * writes it; this resolves the wire name first, so a type that would not replay
     * as itself is refused here too.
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
     * @throws UnsupportedTransactionType when the type would not replay as itself — its wire name is
     *     unregistered or belongs to another type (programmer error; see {@see TransactionTypeNames::wireNameOf()})
     */
    public static function transaction(Transaction $transaction): array
    {
        return new BillingTransactionCodec()->encode(
            $transaction,
            TransactionTypeNames::default()->wireNameOf($transaction->type),
        );
    }

    /**
     * Reads {@see transaction()} back, resolving the stored wire name through
     * {@see TransactionTypeNames::default()}.
     *
     * @throws UnsupportedTransactionType when no type is registered under the stored name (programmer error)
     */
    public static function transactionFrom(mixed $payload): Transaction
    {
        $data = self::fields($payload);

        return new BillingTransactionCodec()->decode(
            $data,
            TransactionTypeNames::default()->named(Type\non_empty_string()->coerce($data['type'] ?? null)),
        );
    }

    /**
     * Who settles each tax code of an agency placement or reversal, one entry
     * per code in the breakdown's order:
     * `[{"code": "TAX", "settled_by": "principal"}, {"code": "OTHER", "settled_by": "agent"}]`.
     * A list rather than a map keyed by code, so a code that reads as a number
     * stays a string through storage. Null when the agent settles every code, so
     * the event leaves the key out and a placement that routes nothing to a
     * principal stores no routing at all.
     *
     * @param list<TaxTotal>                         $taxes
     * @param array<non-empty-string|int, TaxSettlement> $principalSettled the codes routed to the principal
     *
     * @return list<array{code: non-empty-string, settled_by: non-empty-string}>|null
     */
    public static function taxSettlements(array $taxes, array $principalSettled): ?array
    {
        if ($principalSettled === []) {
            return null;
        }

        return Vec\map($taxes, static fn(TaxTotal $tax): array => [
            'code' => $tax->code,
            'settled_by' => ($principalSettled[$tax->code] ?? TaxSettlement::Agent)->value,
        ]);
    }

    /**
     * Reads {@see taxSettlements()} back, keyed by code. An absent key means the
     * agent settles every code.
     *
     * @return array<non-empty-string|int, TaxSettlement>
     */
    public static function taxSettlementsFrom(mixed $payload): array
    {
        $settlements = [];
        $entries = Type\vec(Type\shape([
            'code' => Type\non_empty_string(),
            'settled_by' => Type\non_empty_string(),
        ]))
            ->coerce($payload ?? []);

        foreach ($entries as $entry) {
            $settlements[$entry['code']] = TaxSettlement::from($entry['settled_by']);
        }

        return $settlements;
    }

    /**
     * @return array<string, mixed>
     */
    private static function fields(mixed $payload): array
    {
        return Type\dict(Type\string(), Type\mixed())->coerce($payload);
    }
}
