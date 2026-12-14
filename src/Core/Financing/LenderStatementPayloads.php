<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Core\Financing;

use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Financing\LenderStatementDiscrepancy;
use JoelButcher\Billing\Contracts\Financing\LenderStatementDiscrepancyKind;
use JoelButcher\Billing\Contracts\Financing\LenderStatementLine;
use JoelButcher\Billing\Contracts\Financing\LenderStatementReport;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Ledger\LedgerPayload;
use JoelButcher\Billing\Core\Shared\PayloadValues;
use Psl\Type;
use Psl\Vec;

/**
 * The single serialization convention for lender statement value objects inside EventSauce
 * event payloads, the lender-statement sibling of {@see PayloadValues}. It defers to
 * {@see LedgerPayload} for the one shape the Ledger context already owns
 * ({@see ExternalRef}), so that value type can never have two wire shapes.
 *
 * These shapes are written into stored events, so they are permanent: add a key with a
 * default rather than renaming or dropping one.
 *
 * @phpstan-type MoneyShape array{amount: non-empty-string, currency: non-empty-string}
 * @phpstan-type ExternalRefShape array{provider: non-empty-string, type: string, id: string}
 * @phpstan-type LineShape array{reference: ExternalRefShape, amount: MoneyShape}
 */
final class LenderStatementPayloads
{
    /**
     * @return LineShape
     */
    public static function line(LenderStatementLine $line): array
    {
        return [
            'reference' => LedgerPayload::externalRef($line->reference),
            'amount' => PayloadValues::money($line->amount),
        ];
    }

    public static function lineFrom(mixed $payload): LenderStatementLine
    {
        $data = self::fields($payload);

        return new LenderStatementLine(
            LedgerPayload::externalRefFrom($data['reference'] ?? null),
            PayloadValues::moneyFrom($data['amount'] ?? null),
        );
    }

    /**
     * @return array{
     *     lender: non-empty-string,
     *     reference: string,
     *     net: MoneyShape,
     *     issued_at: array{second: int, nano: int},
     *     lines: list<LineShape>,
     * }
     */
    public static function report(LenderStatementReport $report): array
    {
        return [
            'lender' => $report->lender->value,
            'reference' => $report->reference,
            'net' => PayloadValues::money($report->net),
            'issued_at' => PayloadValues::instant($report->issuedAt),
            'lines' => Vec\map($report->lines, static fn(LenderStatementLine $line): array => self::line($line)),
        ];
    }

    public static function reportFrom(mixed $payload): LenderStatementReport
    {
        $data = self::fields($payload);
        $lines = Type\vec(Type\mixed())->coerce($data['lines'] ?? null);

        return new LenderStatementReport(
            Provider::fromString(Type\non_empty_string()->coerce($data['lender'] ?? null)),
            Type\string()->coerce($data['reference'] ?? null),
            PayloadValues::moneyFrom($data['net'] ?? null),
            PayloadValues::instantFrom($data['issued_at'] ?? null),
            ...Vec\map($lines, static fn(mixed $line): LenderStatementLine => self::lineFrom($line)),
        );
    }

    /**
     * @return array{
     *     kind: non-empty-string,
     *     reference: ExternalRefShape|null,
     *     stated: MoneyShape,
     *     against: MoneyShape|null,
     * }
     */
    public static function discrepancy(LenderStatementDiscrepancy $discrepancy): array
    {
        return [
            'kind' => $discrepancy->kind->value,
            'reference' => $discrepancy->reference->mapOrElse(
                static fn(): ?array => null,
                static fn(ExternalRef $reference): array => LedgerPayload::externalRef($reference),
            ),
            'stated' => PayloadValues::money($discrepancy->stated),
            'against' => $discrepancy->against->mapOrElse(
                static fn(): ?array => null,
                static fn(Money $money): array => PayloadValues::money($money),
            ),
        ];
    }

    /**
     * Rebuilds the discrepancy through the factory its kind names, never through a
     * constructor, so a stored payload meets the same refusals a freshly raised one did.
     */
    public static function discrepancyFrom(mixed $payload): LenderStatementDiscrepancy
    {
        $data = self::fields($payload);
        $kind = LenderStatementDiscrepancyKind::from(Type\non_empty_string()->coerce($data['kind'] ?? null));
        $stated = PayloadValues::moneyFrom($data['stated'] ?? null);

        return match ($kind) {
            LenderStatementDiscrepancyKind::UnmatchedLine => self::unmatchedLineFrom(
                $data['reference'] ?? null,
                $stated,
            ),
            LenderStatementDiscrepancyKind::AmountMismatch => self::amountMismatchFrom(
                $data['reference'] ?? null,
                $stated,
                $data['against'] ?? null,
            ),
            LenderStatementDiscrepancyKind::NetMismatch => self::netMismatchFrom($stated, $data['against'] ?? null),
        };
    }

    private static function unmatchedLineFrom(mixed $reference, Money $stated): LenderStatementDiscrepancy
    {
        if ($reference === null) {
            throw new InvalidArgumentException('An unmatched_line discrepancy payload must carry its reference.');
        }

        return LenderStatementDiscrepancy::unmatchedLine(
            new LenderStatementLine(LedgerPayload::externalRefFrom($reference), $stated),
        );
    }

    private static function amountMismatchFrom(
        mixed $reference,
        Money $stated,
        mixed $against,
    ): LenderStatementDiscrepancy {
        if ($reference === null || $against === null) {
            throw new InvalidArgumentException(
                'An amount_mismatch discrepancy payload must carry its reference and against.',
            );
        }

        return LenderStatementDiscrepancy::amountMismatch(
            new LenderStatementLine(LedgerPayload::externalRefFrom($reference), $stated),
            PayloadValues::moneyFrom($against),
        );
    }

    private static function netMismatchFrom(Money $stated, mixed $against): LenderStatementDiscrepancy
    {
        if ($against === null) {
            throw new InvalidArgumentException('A net_mismatch discrepancy payload must carry its against figure.');
        }

        return LenderStatementDiscrepancy::netMismatch($stated, PayloadValues::moneyFrom($against));
    }

    /**
     * @return array<string, mixed>
     */
    private static function fields(mixed $payload): array
    {
        return Type\dict(Type\string(), Type\mixed())->coerce($payload);
    }
}
