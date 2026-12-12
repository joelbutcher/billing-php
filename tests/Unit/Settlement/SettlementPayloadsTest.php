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
use JoelButcher\Billing\Contracts\Settlement\SettlementLine;
use JoelButcher\Billing\Contracts\Settlement\SettlementLineType;
use JoelButcher\Billing\Contracts\Settlement\SettlementReport;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Settlement\SettlementPayloads;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(SettlementPayloads::class)]
final class SettlementPayloadsTest extends TestCase
{
    private function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }

    private function line(string $charge = 'ch_1', string $gross = '100.00', string $fee = '3.00'): SettlementLine
    {
        return new SettlementLine(
            SettlementLineType::Charge,
            new ExternalRef(Provider::fromString('stripe'), 'charge', $charge),
            $this->gbp($gross),
            $this->gbp($fee),
        );
    }

    private function ledger(string $amount = '100.00'): Transaction
    {
        return new Transaction(
            TransactionId::fromString('txn-1'),
            new Charge(),
            $this->gbp($amount),
            new ExternalRef(Provider::fromString('stripe'), 'charge', 'ch_1'),
            new Provenance(ProvenanceType::Payment, 'pay-1'),
            Instant::of(1_750_000_000),
        );
    }

    /**
     * The wire shape the Ledger context produces for {@see ledger()}.
     *
     * @param non-empty-string $amount
     *
     * @return array{
     *     id: non-empty-string,
     *     type: non-empty-string,
     *     money: array{amount: non-empty-string, currency: non-empty-string},
     *     external_ref: array{provider: non-empty-string, type: string, id: string},
     *     provenance: array{type: non-empty-string, reference: non-empty-string},
     *     occurred_at: array{second: int, nano: int},
     * }
     */
    private function ledgerShape(string $amount = '100.00'): array
    {
        return [
            'id' => 'txn-1',
            'type' => 'charge',
            'money' => ['amount' => $amount, 'currency' => 'GBP'],
            'external_ref' => ['provider' => 'stripe', 'type' => 'charge', 'id' => 'ch_1'],
            'provenance' => ['type' => 'payment', 'reference' => 'pay-1'],
            'occurred_at' => ['second' => 1_750_000_000, 'nano' => 0],
        ];
    }

    private function report(): SettlementReport
    {
        return new SettlementReport(
            Provider::fromString('stripe'),
            new ExternalRef(Provider::fromString('stripe'), 'payout', 'po_1'),
            $this->gbp('97.00'),
            Instant::of(1_750_000_000),
            $this->line(),
        );
    }

    #[Test]
    public function aLineEncodesToItsExactWireShape(): void
    {
        self::assertSame(
            [
                'type' => 'charge',
                'reference' => ['provider' => 'stripe', 'type' => 'charge', 'id' => 'ch_1'],
                'gross' => ['amount' => '100.00', 'currency' => 'GBP'],
                'fee' => ['amount' => '3.00', 'currency' => 'GBP'],
            ],
            SettlementPayloads::line($this->line()),
        );
    }

    #[Test]
    public function aLineRoundTrips(): void
    {
        $restored = SettlementPayloads::lineFrom(SettlementPayloads::line($this->line()));

        self::assertTrue($restored->equals($this->line()));
    }

    #[Test]
    public function aRefundLineEncodesItsTypeAndKeepsItsSignsThroughARoundTrip(): void
    {
        $refund = new SettlementLine(
            SettlementLineType::Refund,
            new ExternalRef(Provider::fromString('stripe'), 'refund', 're_1'),
            $this->gbp('-50.00'),
            $this->gbp('-1.50'),
        );

        self::assertSame(
            [
                'type' => 'refund',
                'reference' => ['provider' => 'stripe', 'type' => 'refund', 'id' => 're_1'],
                'gross' => ['amount' => '-50.00', 'currency' => 'GBP'],
                'fee' => ['amount' => '-1.50', 'currency' => 'GBP'],
            ],
            SettlementPayloads::line($refund),
        );
        self::assertTrue(SettlementPayloads::lineFrom(SettlementPayloads::line($refund))->equals($refund));
    }

    #[Test]
    public function aReportEncodesToItsExactWireShape(): void
    {
        self::assertSame(
            [
                'provider' => 'stripe',
                'payout' => ['provider' => 'stripe', 'type' => 'payout', 'id' => 'po_1'],
                'declared_payout' => ['amount' => '97.00', 'currency' => 'GBP'],
                'settled_at' => ['second' => 1_750_000_000, 'nano' => 0],
                'lines' => [
                    [
                        'type' => 'charge',
                        'reference' => ['provider' => 'stripe', 'type' => 'charge', 'id' => 'ch_1'],
                        'gross' => ['amount' => '100.00', 'currency' => 'GBP'],
                        'fee' => ['amount' => '3.00', 'currency' => 'GBP'],
                    ],
                ],
            ],
            SettlementPayloads::report($this->report()),
        );
    }

    #[Test]
    public function aReportRoundTrips(): void
    {
        $restored = SettlementPayloads::reportFrom(SettlementPayloads::report($this->report()));

        self::assertTrue($restored->provider->equals(Provider::fromString('stripe')));
        self::assertTrue($restored->payout->equals($this->report()->payout));
        self::assertTrue($restored->declaredPayout->isEqualTo($this->gbp('97.00')));
        self::assertTrue($restored->settledAt->isEqualTo(Instant::of(1_750_000_000)));
        self::assertCount(1, $restored->lines);
        self::assertTrue($restored->lines->at(0)->equals($this->line()));
    }

    #[Test]
    public function anUnmatchedLineDiscrepancyEncodesTheLineAndNoAmounts(): void
    {
        self::assertSame(
            [
                'kind' => 'unmatched_line',
                'line' => [
                    'type' => 'charge',
                    'reference' => ['provider' => 'stripe', 'type' => 'charge', 'id' => 'ch_1'],
                    'gross' => ['amount' => '100.00', 'currency' => 'GBP'],
                    'fee' => ['amount' => '3.00', 'currency' => 'GBP'],
                ],
                'transaction' => null,
                'declared' => null,
                'expected' => null,
            ],
            SettlementPayloads::discrepancy(SettlementDiscrepancy::unmatchedLine($this->line())),
        );
    }

    #[Test]
    public function aPayoutMismatchDiscrepancyEncodesBothAmountsAndNoLine(): void
    {
        self::assertSame(
            [
                'kind' => 'payout_mismatch',
                'line' => null,
                'transaction' => null,
                'declared' => ['amount' => '90.00', 'currency' => 'GBP'],
                'expected' => ['amount' => '97.00', 'currency' => 'GBP'],
            ],
            SettlementPayloads::discrepancy(SettlementDiscrepancy::payoutMismatch(
                $this->gbp('90.00'),
                $this->gbp('97.00'),
            )),
        );
    }

    #[Test]
    public function anAmountMismatchDiscrepancyEncodesTheLineAndTheLedgerTransaction(): void
    {
        self::assertSame(
            [
                'kind' => 'amount_mismatch',
                'line' => [
                    'type' => 'charge',
                    'reference' => ['provider' => 'stripe', 'type' => 'charge', 'id' => 'ch_1'],
                    'gross' => ['amount' => '99.99', 'currency' => 'GBP'],
                    'fee' => ['amount' => '3.00', 'currency' => 'GBP'],
                ],
                'transaction' => $this->ledgerShape(),
                'declared' => null,
                'expected' => null,
            ],
            SettlementPayloads::discrepancy(SettlementDiscrepancy::amountMismatch(
                $this->line('ch_1', '99.99'),
                $this->ledger(),
            )),
        );
    }

    #[Test]
    public function anAmountMismatchDiscrepancyRoundTrips(): void
    {
        $discrepancy = SettlementDiscrepancy::amountMismatch($this->line('ch_1', '99.99'), $this->ledger());

        $restored = SettlementPayloads::discrepancyFrom(SettlementPayloads::discrepancy($discrepancy));

        self::assertTrue($restored->equals($discrepancy));
    }

    #[Test]
    public function anAmountMismatchDiscrepancyPayloadWithoutItsLineIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An amount_mismatch discrepancy payload must carry its line and transaction.');

        SettlementPayloads::discrepancyFrom([
            'kind' => 'amount_mismatch',
            'line' => null,
            'transaction' => $this->ledgerShape(),
        ]);
    }

    #[Test]
    public function anAmountMismatchDiscrepancyPayloadWithoutItsTransactionIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An amount_mismatch discrepancy payload must carry its line and transaction.');

        SettlementPayloads::discrepancyFrom([
            'kind' => 'amount_mismatch',
            'line' => SettlementPayloads::line($this->line('ch_1', '99.99')),
            'transaction' => null,
        ]);
    }

    #[Test]
    public function anUnsettledTransactionDiscrepancyEncodesTheLedgerFactAndNothingElse(): void
    {
        self::assertSame(
            [
                'kind' => 'unsettled_transaction',
                'line' => null,
                'transaction' => $this->ledgerShape(),
                'declared' => null,
                'expected' => null,
            ],
            SettlementPayloads::discrepancy(SettlementDiscrepancy::unsettledTransaction($this->ledger())),
        );
    }

    #[Test]
    public function anUnsettledTransactionDiscrepancyRoundTrips(): void
    {
        $discrepancy = SettlementDiscrepancy::unsettledTransaction($this->ledger());

        $restored = SettlementPayloads::discrepancyFrom(SettlementPayloads::discrepancy($discrepancy));

        self::assertTrue($restored->equals($discrepancy));
    }

    #[Test]
    public function anUnsettledTransactionPayloadWithoutItsTransactionIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An unsettled_transaction discrepancy payload must carry its transaction.');

        SettlementPayloads::discrepancyFrom(['kind' => 'unsettled_transaction', 'transaction' => null]);
    }

    #[Test]
    public function anUnmatchedLineDiscrepancyRoundTrips(): void
    {
        $discrepancy = SettlementDiscrepancy::unmatchedLine($this->line());

        $restored = SettlementPayloads::discrepancyFrom(SettlementPayloads::discrepancy($discrepancy));

        self::assertTrue($restored->equals($discrepancy));
    }

    #[Test]
    public function aPayoutMismatchDiscrepancyRoundTrips(): void
    {
        $discrepancy = SettlementDiscrepancy::payoutMismatch($this->gbp('90.00'), $this->gbp('97.00'));

        $restored = SettlementPayloads::discrepancyFrom(SettlementPayloads::discrepancy($discrepancy));

        self::assertTrue($restored->equals($discrepancy));
    }

    #[Test]
    public function anUnmatchedLineDiscrepancyPayloadWithoutALineIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An unmatched_line discrepancy payload must carry its line.');

        SettlementPayloads::discrepancyFrom(['kind' => 'unmatched_line', 'line' => null]);
    }

    #[Test]
    public function aPayoutMismatchDiscrepancyPayloadWithoutAmountsIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A payout_mismatch discrepancy payload must carry declared and expected.');

        SettlementPayloads::discrepancyFrom(['kind' => 'payout_mismatch', 'declared' => null, 'expected' => null]);
    }

    #[Test]
    public function aPayoutMismatchDiscrepancyPayloadMissingOnlyDeclaredIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A payout_mismatch discrepancy payload must carry declared and expected.');

        SettlementPayloads::discrepancyFrom([
            'kind' => 'payout_mismatch',
            'declared' => null,
            'expected' => ['amount' => '97.00', 'currency' => 'GBP'],
        ]);
    }

    #[Test]
    public function aPayoutMismatchDiscrepancyPayloadMissingOnlyExpectedIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A payout_mismatch discrepancy payload must carry declared and expected.');

        SettlementPayloads::discrepancyFrom([
            'kind' => 'payout_mismatch',
            'declared' => ['amount' => '90.00', 'currency' => 'GBP'],
            'expected' => null,
        ]);
    }
}
