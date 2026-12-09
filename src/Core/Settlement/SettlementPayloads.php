<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Settlement;

use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Settlement\SettlementDiscrepancy;
use JoelButcher\Billing\Contracts\Settlement\SettlementDiscrepancyKind;
use JoelButcher\Billing\Contracts\Settlement\SettlementLine;
use JoelButcher\Billing\Contracts\Settlement\SettlementLineType;
use JoelButcher\Billing\Contracts\Settlement\SettlementReport;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\LedgerPayload;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use Psl\Type;
use Psl\Vec;

/**
 * The single serialization convention for Settlement value objects inside
 * EventSauce event payloads — the settlement-context sibling of
 * {@see PayloadValues}. It defers to {@see LedgerPayload} for the shapes the
 * Ledger context already owns ({@see \JoelButcher\Billing\Contracts\Shared\ExternalRef},
 * {@see \JoelButcher\Billing\Contracts\Ledger\Transaction}) so the one wire shape
 * per value type can never drift between contexts.
 *
 * @phpstan-type MoneyShape array{amount: non-empty-string, currency: non-empty-string}
 * @phpstan-type ExternalRefShape array{provider: non-empty-string, type: string, id: string}
 * @phpstan-type LineShape array{
 *     type: non-empty-string,
 *     reference: ExternalRefShape,
 *     gross: MoneyShape,
 *     fee: MoneyShape,
 * }
 * @phpstan-type TransactionShape array{
 *     id: non-empty-string,
 *     type: non-empty-string,
 *     money: MoneyShape,
 *     external_ref: ExternalRefShape,
 *     provenance: array{type: non-empty-string, reference: non-empty-string},
 *     occurred_at: array{second: int, nano: int},
 * }
 */
final class SettlementPayloads
{
    /**
     * @return LineShape
     */
    public static function line(SettlementLine $line): array
    {
        return [
            'type' => $line->type->value,
            'reference' => LedgerPayload::externalRef($line->reference),
            'gross' => PayloadValues::money($line->gross),
            'fee' => PayloadValues::money($line->fee),
        ];
    }

    public static function lineFrom(mixed $payload): SettlementLine
    {
        $data = self::fields($payload);

        return new SettlementLine(
            SettlementLineType::from(Type\non_empty_string()->coerce($data['type'] ?? null)),
            LedgerPayload::externalRefFrom($data['reference'] ?? null),
            PayloadValues::moneyFrom($data['gross'] ?? null),
            PayloadValues::moneyFrom($data['fee'] ?? null),
        );
    }

    /**
     * @return array{
     *     provider: non-empty-string,
     *     payout: ExternalRefShape,
     *     declared_payout: MoneyShape,
     *     settled_at: array{second: int, nano: int},
     *     lines: list<LineShape>,
     * }
     */
    public static function report(SettlementReport $report): array
    {
        return [
            'provider' => $report->provider->value,
            'payout' => LedgerPayload::externalRef($report->payout),
            'declared_payout' => PayloadValues::money($report->declaredPayout),
            'settled_at' => PayloadValues::instant($report->settledAt),
            'lines' => Vec\map($report->lines, static fn(SettlementLine $line): array => self::line($line)),
        ];
    }

    public static function reportFrom(mixed $payload): SettlementReport
    {
        $data = self::fields($payload);
        $lines = Type\vec(Type\mixed())->coerce($data['lines'] ?? null);

        return new SettlementReport(
            Provider::fromString(Type\non_empty_string()->coerce($data['provider'] ?? null)),
            LedgerPayload::externalRefFrom($data['payout'] ?? null),
            PayloadValues::moneyFrom($data['declared_payout'] ?? null),
            PayloadValues::instantFrom($data['settled_at'] ?? null),
            ...Vec\map($lines, static fn(mixed $line): SettlementLine => self::lineFrom($line)),
        );
    }

    /**
     * @return array{
     *     kind: non-empty-string,
     *     line: LineShape|null,
     *     transaction: TransactionShape|null,
     *     declared: MoneyShape|null,
     *     expected: MoneyShape|null,
     * }
     */
    public static function discrepancy(SettlementDiscrepancy $discrepancy): array
    {
        return [
            'kind' => $discrepancy->kind->value,
            'line' => $discrepancy->line->mapOrElse(
                static fn(): ?array => null,
                static fn(SettlementLine $line): array => self::line($line),
            ),
            'transaction' => $discrepancy->transaction->mapOrElse(
                static fn(): ?array => null,
                static fn(Transaction $transaction): array => LedgerPayload::transaction($transaction),
            ),
            'declared' => $discrepancy->declared->mapOrElse(
                static fn(): ?array => null,
                static fn(Money $money): array => PayloadValues::money($money),
            ),
            'expected' => $discrepancy->expected->mapOrElse(
                static fn(): ?array => null,
                static fn(Money $money): array => PayloadValues::money($money),
            ),
        ];
    }

    public static function discrepancyFrom(mixed $payload): SettlementDiscrepancy
    {
        $data = self::fields($payload);
        $kind = SettlementDiscrepancyKind::from(Type\non_empty_string()->coerce($data['kind'] ?? null));

        return match ($kind) {
            SettlementDiscrepancyKind::UnmatchedLine => self::unmatchedLineFrom($data['line'] ?? null),
            SettlementDiscrepancyKind::AmountMismatch => self::amountMismatchFrom(
                $data['line'] ?? null,
                $data['transaction'] ?? null,
            ),
            SettlementDiscrepancyKind::UnsettledTransaction => self::unsettledTransactionFrom(
                $data['transaction'] ?? null,
            ),
            SettlementDiscrepancyKind::PayoutMismatch => self::payoutMismatchFrom(
                $data['declared'] ?? null,
                $data['expected'] ?? null,
            ),
        };
    }

    private static function unmatchedLineFrom(mixed $line): SettlementDiscrepancy
    {
        if ($line === null) {
            throw new InvalidArgumentException('An unmatched_line discrepancy payload must carry its line.');
        }

        return SettlementDiscrepancy::unmatchedLine(self::lineFrom($line));
    }

    private static function amountMismatchFrom(mixed $line, mixed $transaction): SettlementDiscrepancy
    {
        if ($line === null || $transaction === null) {
            throw new InvalidArgumentException(
                'An amount_mismatch discrepancy payload must carry its line and transaction.',
            );
        }

        return SettlementDiscrepancy::amountMismatch(
            self::lineFrom($line),
            LedgerPayload::transactionFrom($transaction),
        );
    }

    private static function unsettledTransactionFrom(mixed $transaction): SettlementDiscrepancy
    {
        if ($transaction === null) {
            throw new InvalidArgumentException(
                'An unsettled_transaction discrepancy payload must carry its transaction.',
            );
        }

        return SettlementDiscrepancy::unsettledTransaction(LedgerPayload::transactionFrom($transaction));
    }

    private static function payoutMismatchFrom(mixed $declared, mixed $expected): SettlementDiscrepancy
    {
        if ($declared === null || $expected === null) {
            throw new InvalidArgumentException(
                'A payout_mismatch discrepancy payload must carry declared and expected.',
            );
        }

        return SettlementDiscrepancy::payoutMismatch(
            PayloadValues::moneyFrom($declared),
            PayloadValues::moneyFrom($expected),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function fields(mixed $payload): array
    {
        return Type\dict(Type\string(), Type\mixed())->coerce($payload);
    }
}
