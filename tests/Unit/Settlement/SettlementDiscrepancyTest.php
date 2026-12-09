<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Settlement;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Billing\Contracts\Ledger\Transaction;
use JoelButcher\Billing\Contracts\Ledger\TransactionId;
use JoelButcher\Billing\Contracts\Ledger\TransactionTypes\Charge;
use JoelButcher\Billing\Contracts\Settlement\SettlementDiscrepancy;
use JoelButcher\Billing\Contracts\Settlement\SettlementDiscrepancyKind;
use JoelButcher\Billing\Contracts\Settlement\SettlementLine;
use JoelButcher\Billing\Contracts\Settlement\SettlementLineType;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(SettlementDiscrepancy::class)]
#[CoversClass(SettlementDiscrepancyKind::class)]
final class SettlementDiscrepancyTest extends TestCase
{
    private function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }

    private function line(string $charge = 'ch_unknown', string $gross = '50.00', string $fee = '0.00'): SettlementLine
    {
        return new SettlementLine(
            SettlementLineType::Charge,
            new ExternalRef(Provider::fromString('stripe'), 'charge', $charge),
            $this->gbp($gross),
            $this->gbp($fee),
        );
    }

    private function ledger(string $id = 'txn-1', string $amount = '50.00'): Transaction
    {
        return new Transaction(
            TransactionId::fromString($id),
            new Charge(),
            $this->gbp($amount),
            new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_unknown'),
            new Provenance(ProvenanceType::Payment, 'pay-1'),
            Instant::of(1_750_000_000),
        );
    }

    #[Test]
    public function kindsAreStableWireValues(): void
    {
        self::assertSame('unmatched_line', SettlementDiscrepancyKind::UnmatchedLine->value);
        self::assertSame('amount_mismatch', SettlementDiscrepancyKind::AmountMismatch->value);
        self::assertSame('payout_mismatch', SettlementDiscrepancyKind::PayoutMismatch->value);
        self::assertSame('unsettled_transaction', SettlementDiscrepancyKind::UnsettledTransaction->value);
    }

    #[Test]
    public function anAmountMismatchCarriesTheLineAndTheLedgerTransaction(): void
    {
        $discrepancy = SettlementDiscrepancy::amountMismatch($this->line(gross: '49.00'), $this->ledger());

        self::assertSame(SettlementDiscrepancyKind::AmountMismatch, $discrepancy->kind);
        self::assertTrue($discrepancy->line->isSomeAnd(fn(SettlementLine $line): bool => $line->equals($this->line(
            gross: '49.00',
        ))));
        self::assertTrue($discrepancy->transaction->isSomeAnd(fn(Transaction $transaction): bool => $transaction->money->isEqualTo($this->gbp(
            '50.00',
        ))));
        self::assertTrue($discrepancy->declared->isNone());
        self::assertTrue($discrepancy->expected->isNone());
    }

    #[Test]
    public function anUnsettledTransactionCarriesOnlyTheLedgerFact(): void
    {
        $discrepancy = SettlementDiscrepancy::unsettledTransaction($this->ledger());

        self::assertSame(SettlementDiscrepancyKind::UnsettledTransaction, $discrepancy->kind);
        self::assertTrue($discrepancy->transaction->isSomeAnd(
            fn(Transaction $transaction): bool => $transaction->equals($this->ledger()),
        ));
        self::assertTrue($discrepancy->line->isNone());
        self::assertTrue($discrepancy->declared->isNone());
        self::assertTrue($discrepancy->expected->isNone());
    }

    #[Test]
    public function unsettledTransactionsAreEqualOnlyForTheSameLedgerFact(): void
    {
        $discrepancy = SettlementDiscrepancy::unsettledTransaction($this->ledger());

        self::assertTrue($discrepancy->equals(SettlementDiscrepancy::unsettledTransaction($this->ledger())));
        self::assertFalse($discrepancy->equals(SettlementDiscrepancy::unsettledTransaction($this->ledger('txn-2'))));
    }

    #[Test]
    public function anUnsettledTransactionIsNeverEqualToAnAmountMismatchOnTheSameTransaction(): void
    {
        $unsettled = SettlementDiscrepancy::unsettledTransaction($this->ledger());
        $mismatch = SettlementDiscrepancy::amountMismatch($this->line(gross: '49.00'), $this->ledger());

        self::assertFalse($unsettled->equals($mismatch));
        self::assertFalse($mismatch->equals($unsettled));
    }

    #[Test]
    public function anAmountMismatchOnAgreeingAmountsIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An amount mismatch requires the line gross and the ledger amount to differ.');

        SettlementDiscrepancy::amountMismatch($this->line(gross: '50.00'), $this->ledger());
    }

    #[Test]
    public function amountMismatchesAreEqualOnlyForTheSameLineAndTransaction(): void
    {
        $discrepancy = SettlementDiscrepancy::amountMismatch($this->line(gross: '49.00'), $this->ledger());

        self::assertTrue($discrepancy->equals(SettlementDiscrepancy::amountMismatch(
            $this->line(gross: '49.00'),
            $this->ledger(),
        )));
        self::assertFalse($discrepancy->equals(SettlementDiscrepancy::amountMismatch(
            $this->line(gross: '48.00'),
            $this->ledger(),
        )));
        self::assertFalse($discrepancy->equals(SettlementDiscrepancy::amountMismatch(
            $this->line(gross: '49.00'),
            $this->ledger('txn-2'),
        )));
    }

    #[Test]
    public function anAmountMismatchIsNeverEqualToAnUnmatchedLineForTheSameLine(): void
    {
        $mismatch = SettlementDiscrepancy::amountMismatch($this->line(gross: '49.00'), $this->ledger());
        $unmatched = SettlementDiscrepancy::unmatchedLine($this->line(gross: '49.00'));

        self::assertFalse($mismatch->equals($unmatched));
        self::assertFalse($unmatched->equals($mismatch));
    }

    #[Test]
    public function anUnmatchedLineDiscrepancyCarriesTheFullLine(): void
    {
        $discrepancy = SettlementDiscrepancy::unmatchedLine($this->line());

        self::assertSame(SettlementDiscrepancyKind::UnmatchedLine, $discrepancy->kind);
        self::assertTrue($discrepancy->line->isSomeAnd(fn(SettlementLine $line): bool => $line->equals($this->line())));
        self::assertTrue($discrepancy->transaction->isNone());
        self::assertTrue($discrepancy->declared->isNone());
        self::assertTrue($discrepancy->expected->isNone());
    }

    #[Test]
    public function aPayoutMismatchDiscrepancyCarriesDeclaredAndExpected(): void
    {
        $discrepancy = SettlementDiscrepancy::payoutMismatch($this->gbp('90.00'), $this->gbp('97.00'));

        self::assertSame(SettlementDiscrepancyKind::PayoutMismatch, $discrepancy->kind);
        self::assertTrue($discrepancy->line->isNone());
        self::assertTrue($discrepancy->transaction->isNone());
        self::assertTrue($discrepancy->declared->isSomeAnd(fn(Money $money): bool => $money->isEqualTo($this->gbp(
            '90.00',
        ))));
        self::assertTrue($discrepancy->expected->isSomeAnd(fn(Money $money): bool => $money->isEqualTo($this->gbp(
            '97.00',
        ))));
    }

    #[Test]
    public function aPayoutMismatchOfEqualAmountsIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A payout mismatch requires the declared and expected amounts to differ.');

        SettlementDiscrepancy::payoutMismatch($this->gbp('97.00'), $this->gbp('97.00'));
    }

    #[Test]
    public function aPayoutMismatchAcrossCurrenciesIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A payout mismatch must compare amounts in one currency.');

        SettlementDiscrepancy::payoutMismatch($this->gbp('90.00'), Money::of('97.00', 'EUR'));
    }

    #[Test]
    public function unmatchedLineDiscrepanciesAreEqualOnlyForTheSameLine(): void
    {
        $discrepancy = SettlementDiscrepancy::unmatchedLine($this->line());

        self::assertTrue($discrepancy->equals(SettlementDiscrepancy::unmatchedLine($this->line())));
        self::assertFalse($discrepancy->equals(SettlementDiscrepancy::unmatchedLine($this->line('ch_other'))));
    }

    #[Test]
    public function payoutMismatchDiscrepanciesAreEqualOnlyForTheSameAmounts(): void
    {
        $discrepancy = SettlementDiscrepancy::payoutMismatch($this->gbp('90.00'), $this->gbp('97.00'));

        self::assertTrue($discrepancy->equals(SettlementDiscrepancy::payoutMismatch(
            $this->gbp('90.00'),
            $this->gbp('97.00'),
        )));
        self::assertFalse($discrepancy->equals(SettlementDiscrepancy::payoutMismatch(
            $this->gbp('91.00'),
            $this->gbp('97.00'),
        )));
        self::assertFalse($discrepancy->equals(SettlementDiscrepancy::payoutMismatch(
            $this->gbp('90.00'),
            $this->gbp('98.00'),
        )));
    }

    #[Test]
    public function discrepanciesOfDifferentKindsAreNeverEqual(): void
    {
        $unmatched = SettlementDiscrepancy::unmatchedLine($this->line());
        $mismatch = SettlementDiscrepancy::payoutMismatch($this->gbp('90.00'), $this->gbp('97.00'));

        self::assertFalse($unmatched->equals($mismatch));
        self::assertFalse($mismatch->equals($unmatched));
    }
}
