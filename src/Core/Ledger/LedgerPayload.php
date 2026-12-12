<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Ledger;

use JoelButcher\Billing\Contracts\Ledger\AccountingPeriod;
use JoelButcher\Billing\Contracts\Ledger\AccountReference;
use JoelButcher\Billing\Contracts\Ledger\AccountType;
use JoelButcher\Billing\Contracts\Ledger\JournalEntry;
use JoelButcher\Billing\Contracts\Ledger\JournalLine;
use JoelButcher\Billing\Contracts\Ledger\JournalSide;
use JoelButcher\Billing\Contracts\Ledger\JournalSource;
use JoelButcher\Billing\Contracts\Ledger\JournalSourceType;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\TaxSettlement;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\UnsupportedTransactionType;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ordering\OrderingPayloads;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use Psl\Collection\Vector;
use Psl\Type;
use Psl\Vec;

/**
 * The wire shapes for Ledger value objects inside event payloads, the ledger's
 * counterpart to {@see PayloadValues} (which it uses for `Money` and `Instant`).
 *
 * Every ledger event encodes its value objects through these helpers. The shapes
 * are written into stored events, so they are permanent, and one encoding per
 * type is what keeps history readable.
 */
final class LedgerPayload
{
    /**
     * @return array{label: non-empty-string, closes_at: array{second: int, nano: int}}
     */
    public static function accountingPeriod(AccountingPeriod $period): array
    {
        return ['label' => $period->label, 'closes_at' => PayloadValues::instant($period->closesAt)];
    }

    public static function accountingPeriodFrom(mixed $payload): AccountingPeriod
    {
        $data = self::fields($payload);

        return new AccountingPeriod(
            Type\non_empty_string()->coerce($data['label'] ?? null),
            PayloadValues::instantFrom($data['closes_at'] ?? null),
        );
    }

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
        return ['type' => $provenance->type->value, 'reference' => $provenance->reference];
    }

    public static function provenanceFrom(mixed $payload): Provenance
    {
        $data = self::fields($payload);

        return new Provenance(
            ProvenanceType::from(Type\non_empty_string()->coerce($data['type'] ?? null)),
            Type\non_empty_string()->coerce($data['reference'] ?? null),
        );
    }

    /**
     * @return array{type: non-empty-string, reference: non-empty-string}
     */
    public static function journalSource(JournalSource $source): array
    {
        return ['type' => $source->type->value, 'reference' => $source->reference];
    }

    public static function journalSourceFrom(mixed $payload): JournalSource
    {
        $data = self::fields($payload);
        $reference = Type\non_empty_string()->coerce($data['reference'] ?? null);

        return match (JournalSourceType::from(Type\non_empty_string()->coerce($data['type'] ?? null))) {
            JournalSourceType::Transaction => JournalSource::fromTransaction(TransactionId::fromString($reference)),
            JournalSourceType::Event => JournalSource::fromEvent($reference),
        };
    }

    /**
     * @return array{type: non-empty-string, code: non-empty-string}
     */
    public static function accountReference(AccountReference $account): array
    {
        return ['type' => $account->type->value, 'code' => $account->code];
    }

    public static function accountReferenceFrom(mixed $payload): AccountReference
    {
        $data = self::fields($payload);

        return new AccountReference(
            AccountType::from(Type\non_empty_string()->coerce($data['type'] ?? null)),
            Type\non_empty_string()->coerce($data['code'] ?? null),
        );
    }

    /**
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
     * `taxes` is written only when the fact carries a breakdown, in the same shape
     * `billing.order.placed` and `billing.order.netted_to_credit` store
     * ({@see OrderingPayloads::taxBreakdown()}). An untaxed fact has no `taxes`
     * key, and a stored payload with no key decodes to no breakdown.
     *
     * @throws UnsupportedTransactionType when the type would not replay as itself — its wire name is
     *     unregistered or belongs to another type (programmer error; see {@see TransactionTypeNames::wireNameOf()})
     */
    public static function transaction(Transaction $transaction): array
    {
        $payload = [
            'id' => $transaction->id->value,
            'type' => TransactionTypeNames::default()->wireNameOf($transaction->type),
            'money' => PayloadValues::money($transaction->money),
            'external_ref' => self::externalRef($transaction->externalRef),
            'provenance' => self::provenance($transaction->provenance),
            'occurred_at' => PayloadValues::instant($transaction->occurredAt),
        ];

        if ($transaction->taxes !== []) {
            $payload['taxes'] = OrderingPayloads::taxBreakdown($transaction->taxes);
        }

        return $payload;
    }

    public static function transactionFrom(mixed $payload): Transaction
    {
        $data = self::fields($payload);

        return new Transaction(
            TransactionId::fromString(Type\non_empty_string()->coerce($data['id'] ?? null)),
            TransactionTypeNames::default()->named(Type\non_empty_string()->coerce($data['type'] ?? null)),
            PayloadValues::moneyFrom($data['money'] ?? null),
            self::externalRefFrom($data['external_ref'] ?? null),
            self::provenanceFrom($data['provenance'] ?? null),
            PayloadValues::instantFrom($data['occurred_at'] ?? null),
            OrderingPayloads::taxBreakdownFrom($data['taxes'] ?? []),
        );
    }

    /**
     * @return array{
     *     account: array{type: non-empty-string, code: non-empty-string},
     *     amount: array{amount: non-empty-string, currency: non-empty-string},
     *     side: non-empty-string,
     * }
     */
    public static function journalLine(JournalLine $line): array
    {
        return [
            'account' => self::accountReference($line->account),
            'amount' => PayloadValues::money($line->amount),
            'side' => $line->side->value,
        ];
    }

    public static function journalLineFrom(mixed $payload): JournalLine
    {
        $data = self::fields($payload);

        $account = self::accountReferenceFrom($data['account'] ?? null);
        $amount = PayloadValues::moneyFrom($data['amount'] ?? null);

        return match (JournalSide::from(Type\non_empty_string()->coerce($data['side'] ?? null))) {
            JournalSide::Debit => JournalLine::debit($account, $amount),
            JournalSide::Credit => JournalLine::credit($account, $amount),
        };
    }

    /**
     * @return array{
     *     source: array{type: non-empty-string, reference: non-empty-string},
     *     occurred_at: array{second: int, nano: int},
     *     lines: list<array{
     *         account: array{type: non-empty-string, code: non-empty-string},
     *         amount: array{amount: non-empty-string, currency: non-empty-string},
     *         side: non-empty-string,
     *     }>,
     * }
     */
    public static function journalEntry(JournalEntry $entry): array
    {
        return [
            'source' => self::journalSource($entry->source),
            'occurred_at' => PayloadValues::instant($entry->occurredAt),
            'lines' => Vec\map($entry->lines, static fn(JournalLine $line): array => self::journalLine($line)),
        ];
    }

    public static function journalEntryFrom(mixed $payload): JournalEntry
    {
        $data = self::fields($payload);
        $lines = Type\vec(Type\mixed())->coerce($data['lines'] ?? null);

        return JournalEntry::of(
            self::journalSourceFrom($data['source'] ?? null),
            PayloadValues::instantFrom($data['occurred_at'] ?? null),
            new Vector(Vec\map($lines, static fn(mixed $line): JournalLine => self::journalLineFrom($line))),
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
