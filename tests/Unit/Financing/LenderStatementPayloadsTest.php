<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Financing;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Financing\LenderStatementDiscrepancy;
use JoelButcher\Billing\Contracts\Financing\LenderStatementDiscrepancyKind;
use JoelButcher\Billing\Contracts\Financing\LenderStatementLine;
use JoelButcher\Billing\Contracts\Financing\LenderStatementReport;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use JoelButcher\Billing\Contracts\Shared\Provider;
use JoelButcher\Billing\Core\Financing\LenderStatementPayloads;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Type\Exception\CoercionException;
use ValueError;

#[CoversClass(LenderStatementPayloads::class)]
final class LenderStatementPayloadsTest extends TestCase
{
    private function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }

    private function ref(string $id = 'ADV-1'): ExternalRef
    {
        return new ExternalRef(Provider::fromString('acme_lender'), 'advance', $id);
    }

    private function line(string $id = 'ADV-1', string $amount = '900.00'): LenderStatementLine
    {
        return new LenderStatementLine($this->ref($id), $this->gbp($amount));
    }

    private function report(LenderStatementLine ...$lines): LenderStatementReport
    {
        return new LenderStatementReport(
            Provider::fromString('acme_lender'),
            'STMT-1',
            $this->gbp('400.00'),
            Instant::of(1_750_000_000),
            ...$lines,
        );
    }

    #[Test]
    public function aLineEncodesToItsExactWireShape(): void
    {
        self::assertSame(
            [
                'reference' => ['provider' => 'acme_lender', 'type' => 'advance', 'id' => 'ADV-1'],
                'amount' => ['amount' => '900.00', 'currency' => 'GBP'],
            ],
            LenderStatementPayloads::line($this->line()),
        );
    }

    #[Test]
    public function aLineRoundTripsKeepingItsSign(): void
    {
        $clawback = $this->line('CLAW-1', '-500.00');

        self::assertTrue(LenderStatementPayloads::lineFrom(LenderStatementPayloads::line($clawback))->equals(
            $clawback,
        ));
    }

    #[Test]
    public function aLineWithoutItsReferenceIsRejected(): void
    {
        $this->expectException(CoercionException::class);

        LenderStatementPayloads::lineFrom(['amount' => ['amount' => '900.00', 'currency' => 'GBP']]);
    }

    #[Test]
    public function aLineWithoutItsAmountIsRejected(): void
    {
        $this->expectException(CoercionException::class);

        LenderStatementPayloads::lineFrom([
            'reference' => ['provider' => 'acme_lender', 'type' => 'advance', 'id' => 'ADV-1'],
        ]);
    }

    #[Test]
    public function aLinePayloadThatIsNotAMapIsRejected(): void
    {
        $this->expectException(CoercionException::class);

        LenderStatementPayloads::lineFrom('ADV-1');
    }

    #[Test]
    public function aReportEncodesToItsExactWireShape(): void
    {
        self::assertSame(
            [
                'lender' => 'acme_lender',
                'reference' => 'STMT-1',
                'net' => ['amount' => '400.00', 'currency' => 'GBP'],
                'issued_at' => ['second' => 1_750_000_000, 'nano' => 0],
                'lines' => [
                    [
                        'reference' => ['provider' => 'acme_lender', 'type' => 'advance', 'id' => 'ADV-1'],
                        'amount' => ['amount' => '900.00', 'currency' => 'GBP'],
                    ],
                    [
                        'reference' => ['provider' => 'acme_lender', 'type' => 'advance', 'id' => 'CLAW-1'],
                        'amount' => ['amount' => '-500.00', 'currency' => 'GBP'],
                    ],
                ],
            ],
            LenderStatementPayloads::report($this->report($this->line(), $this->line('CLAW-1', '-500.00'))),
        );
    }

    #[Test]
    public function aReportRoundTripsInTheOrderItsLinesWereListed(): void
    {
        $restored = LenderStatementPayloads::reportFrom(LenderStatementPayloads::report($this->report($this->line(), $this->line(
            'CLAW-1',
            '-500.00',
        ))));

        self::assertTrue($restored->lender->equals(Provider::fromString('acme_lender')));
        self::assertSame('STMT-1', $restored->reference);
        self::assertTrue($restored->net->isEqualTo($this->gbp('400.00')));
        self::assertTrue($restored->issuedAt->isEqualTo(Instant::of(1_750_000_000)));
        self::assertCount(2, $restored->lines);
        self::assertTrue($restored->lines->at(0)->equals($this->line()));
        self::assertTrue($restored->lines->at(1)->equals($this->line('CLAW-1', '-500.00')));
    }

    #[Test]
    public function aNilReportRoundTripsWithNoLines(): void
    {
        $payload = LenderStatementPayloads::report($this->report());

        self::assertSame([], $payload['lines']);
        self::assertCount(0, LenderStatementPayloads::reportFrom($payload)->lines);
    }

    #[Test]
    public function aReportPayloadWithoutItsLinesIsRejected(): void
    {
        $this->expectException(CoercionException::class);

        $payload = LenderStatementPayloads::report($this->report());
        unset($payload['lines']);

        LenderStatementPayloads::reportFrom($payload);
    }

    #[Test]
    public function aReportPayloadWithoutItsLenderIsRejected(): void
    {
        $this->expectException(CoercionException::class);

        $payload = LenderStatementPayloads::report($this->report());
        unset($payload['lender']);

        LenderStatementPayloads::reportFrom($payload);
    }

    #[Test]
    public function aReportPayloadWithoutItsReferenceIsRejected(): void
    {
        $this->expectException(CoercionException::class);

        $payload = LenderStatementPayloads::report($this->report());
        unset($payload['reference']);

        LenderStatementPayloads::reportFrom($payload);
    }

    #[Test]
    public function aReportPayloadWithoutItsNetIsRejected(): void
    {
        $this->expectException(CoercionException::class);

        $payload = LenderStatementPayloads::report($this->report());
        unset($payload['net']);

        LenderStatementPayloads::reportFrom($payload);
    }

    #[Test]
    public function aReportPayloadWithoutItsIssueInstantIsRejected(): void
    {
        $this->expectException(CoercionException::class);

        $payload = LenderStatementPayloads::report($this->report());
        unset($payload['issued_at']);

        LenderStatementPayloads::reportFrom($payload);
    }

    #[Test]
    public function aReportPayloadThatIsNotAMapIsRejected(): void
    {
        $this->expectException(CoercionException::class);

        LenderStatementPayloads::reportFrom(null);
    }

    #[Test]
    public function anUnmatchedLineDiscrepancyEncodesItsReferenceAndNoAgainstFigure(): void
    {
        self::assertSame(
            [
                'kind' => 'unmatched_line',
                'reference' => ['provider' => 'acme_lender', 'type' => 'advance', 'id' => 'ADV-1'],
                'stated' => ['amount' => '900.00', 'currency' => 'GBP'],
                'against' => null,
            ],
            LenderStatementPayloads::discrepancy(LenderStatementDiscrepancy::unmatchedLine($this->line())),
        );
    }

    #[Test]
    public function anAmountMismatchDiscrepancyEncodesTheReferenceAndBothFigures(): void
    {
        self::assertSame(
            [
                'kind' => 'amount_mismatch',
                'reference' => ['provider' => 'acme_lender', 'type' => 'advance', 'id' => 'ADV-1'],
                'stated' => ['amount' => '900.00', 'currency' => 'GBP'],
                'against' => ['amount' => '950.00', 'currency' => 'GBP'],
            ],
            LenderStatementPayloads::discrepancy(LenderStatementDiscrepancy::amountMismatch(
                $this->line(),
                $this->gbp('950.00'),
            )),
        );
    }

    #[Test]
    public function aNetMismatchDiscrepancyEncodesNoReferenceAndBothFigures(): void
    {
        self::assertSame(
            [
                'kind' => 'net_mismatch',
                'reference' => null,
                'stated' => ['amount' => '400.00', 'currency' => 'GBP'],
                'against' => ['amount' => '900.00', 'currency' => 'GBP'],
            ],
            LenderStatementPayloads::discrepancy(LenderStatementDiscrepancy::netMismatch(
                $this->gbp('400.00'),
                $this->gbp('900.00'),
            )),
        );
    }

    #[Test]
    public function everyDiscrepancyKindRoundTrips(): void
    {
        $discrepancies = [
            LenderStatementDiscrepancy::unmatchedLine($this->line()),
            LenderStatementDiscrepancy::amountMismatch($this->line(), $this->gbp('950.00')),
            LenderStatementDiscrepancy::netMismatch($this->gbp('400.00'), $this->gbp('900.00')),
        ];

        foreach ($discrepancies as $discrepancy) {
            $restored = LenderStatementPayloads::discrepancyFrom(LenderStatementPayloads::discrepancy($discrepancy));

            self::assertTrue($restored->equals($discrepancy), "{$discrepancy->kind->value} did not round-trip.");
        }
    }

    #[Test]
    public function anUnmatchedLineDiscrepancyPayloadWithoutItsReferenceIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An unmatched_line discrepancy payload must carry its reference.');

        LenderStatementPayloads::discrepancyFrom([
            'kind' => 'unmatched_line',
            'reference' => null,
            'stated' => ['amount' => '900.00', 'currency' => 'GBP'],
            'against' => null,
        ]);
    }

    #[Test]
    public function anAmountMismatchDiscrepancyPayloadWithoutItsReferenceIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An amount_mismatch discrepancy payload must carry its reference and against.');

        LenderStatementPayloads::discrepancyFrom([
            'kind' => 'amount_mismatch',
            'reference' => null,
            'stated' => ['amount' => '900.00', 'currency' => 'GBP'],
            'against' => ['amount' => '950.00', 'currency' => 'GBP'],
        ]);
    }

    #[Test]
    public function anAmountMismatchDiscrepancyPayloadWithoutItsAgainstFigureIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An amount_mismatch discrepancy payload must carry its reference and against.');

        LenderStatementPayloads::discrepancyFrom([
            'kind' => 'amount_mismatch',
            'reference' => ['provider' => 'acme_lender', 'type' => 'advance', 'id' => 'ADV-1'],
            'stated' => ['amount' => '900.00', 'currency' => 'GBP'],
            'against' => null,
        ]);
    }

    #[Test]
    public function aNetMismatchDiscrepancyPayloadWithoutItsAgainstFigureIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A net_mismatch discrepancy payload must carry its against figure.');

        LenderStatementPayloads::discrepancyFrom([
            'kind' => 'net_mismatch',
            'reference' => null,
            'stated' => ['amount' => '400.00', 'currency' => 'GBP'],
            'against' => null,
        ]);
    }

    #[Test]
    public function aDiscrepancyPayloadWithoutItsStatedFigureIsRejected(): void
    {
        $this->expectException(CoercionException::class);

        LenderStatementPayloads::discrepancyFrom([
            'kind' => 'net_mismatch',
            'reference' => null,
            'against' => ['amount' => '900.00', 'currency' => 'GBP'],
        ]);
    }

    #[Test]
    public function aDiscrepancyPayloadOfAnUnknownKindIsRejected(): void
    {
        $this->expectException(ValueError::class);

        LenderStatementPayloads::discrepancyFrom([
            'kind' => 'unsettled_transaction',
            'reference' => null,
            'stated' => ['amount' => '900.00', 'currency' => 'GBP'],
            'against' => null,
        ]);
    }

    #[Test]
    public function aDiscrepancyPayloadWithoutAKindIsRejected(): void
    {
        $this->expectException(CoercionException::class);

        LenderStatementPayloads::discrepancyFrom([
            'reference' => null,
            'stated' => ['amount' => '900.00', 'currency' => 'GBP'],
            'against' => null,
        ]);
    }

    #[Test]
    public function aDiscrepancyPayloadWhoseFiguresAgreeIsRejectedByTheFactoryItIsRebuiltThrough(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('An amount mismatch requires the statement and ledger figures to differ.');

        LenderStatementPayloads::discrepancyFrom([
            'kind' => LenderStatementDiscrepancyKind::AmountMismatch->value,
            'reference' => ['provider' => 'acme_lender', 'type' => 'advance', 'id' => 'ADV-1'],
            'stated' => ['amount' => '900.00', 'currency' => 'GBP'],
            'against' => ['amount' => '900.00', 'currency' => 'GBP'],
        ]);
    }
}
