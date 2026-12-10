<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ordering;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use DomainException;
use JoelButcher\Billing\Contracts\Ordering\CreditableLine;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\TaxLine;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Ordering\TaxTreatment;
use JoelButcher\Billing\Core\Ordering\LineReliefPolicy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function Superscript\Monads\Option\None;

#[CoversClass(LineReliefPolicy::class)]
final class LineReliefPolicyTest extends TestCase
{
    #[Test]
    public function aLineOfAnOrderNeverPlacedHasNoPosition(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Cannot credit a line of an order that was never placed.');

        LineReliefPolicy::position(null, self::order(), self::lines(), self::lineId(), self::gbp('0'), []);
    }

    #[Test]
    public function aLineTheOrderDoesNotHaveHasNoPosition(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Cannot credit line line-9: order order-1 has no such line.');

        LineReliefPolicy::position(
            Instant::of(1_700_000_000),
            self::order(),
            self::lines(),
            LineId::fromString('line-9'),
            self::gbp('0'),
            [],
        );
    }

    #[Test]
    public function aSignedLineHasNothingToCredit(): void
    {
        $credit = new OrderLine(
            self::lineId(),
            None(),
            'Unused term',
            1,
            self::gbp('-10.00'),
            [],
            [],
            self::gbp('-10.00'),
        );

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'Cannot credit line line-1: it is not a charge, so there is nothing on it to credit.',
        );

        LineReliefPolicy::position(
            Instant::of(1_700_000_000),
            self::order(),
            ['line-1' => $credit],
            self::lineId(),
            self::gbp('0'),
            [],
        );
    }

    #[Test]
    public function thePositionIsTheLineAsChargedLessWhatHasBeenRelieved(): void
    {
        $position = LineReliefPolicy::position(
            Instant::of(1_700_000_000),
            self::order(),
            self::lines(),
            self::lineId(),
            self::gbp('40.00'),
            ['VAT' => self::gbp('8.00')],
        );

        self::assertTrue($position->credits->order->equals(self::order()));
        self::assertTrue($position->credits->line->equals(self::lineId()));
        self::assertTrue($position->credits->taxPoint->isEqualTo(Instant::of(1_700_000_000)));
        self::assertTrue($position->chargedNet->isEqualTo(self::gbp('100.00')));
        self::assertTrue($position->creditedNet->isEqualTo(self::gbp('40.00')));
        self::assertCount(2, $position->taxes);
        self::assertSame('VAT', $position->taxes[0]->code);
        self::assertTrue($position->taxes[0]->charged->isEqualTo(self::gbp('20.00')));
        self::assertTrue($position->taxes[0]->credited->isEqualTo(self::gbp('8.00')));
        self::assertSame('ZERO', $position->taxes[1]->code);
        self::assertTrue($position->taxes[1]->charged->isZero());
        self::assertTrue($position->taxes[1]->credited->isZero());
    }

    #[Test]
    public function twoTaxLinesUnderOneCodeAreOneBucket(): void
    {
        $line = new OrderLine(
            self::lineId(),
            None(),
            'Bundle',
            1,
            self::gbp('100.00'),
            [],
            [
                new TaxLine('VAT', 'VAT on goods', TaxTreatment::Exclusive, self::gbp('15.00')),
                new TaxLine('VAT', 'VAT on delivery', TaxTreatment::Exclusive, self::gbp('5.00')),
            ],
            self::gbp('120.00'),
        );

        $position = LineReliefPolicy::position(
            Instant::of(1_700_000_000),
            self::order(),
            ['line-1' => $line],
            self::lineId(),
            self::gbp('0'),
            [],
        );

        self::assertCount(1, $position->taxes);
        self::assertTrue($position->taxes[0]->charged->isEqualTo(self::gbp('20.00')));
    }

    #[Test]
    public function aReliefThatFitsPasses(): void
    {
        LineReliefPolicy::assertFits(self::position(), self::gbp('100.00'), [
            new TaxTotal('VAT', self::gbp('20.00')),
            new TaxTotal('ZERO', self::gbp('0.00')),
        ]);

        $this->addToAssertionCount(1);
    }

    #[Test]
    public function aReliefThatDoesNotFitIsRefusedWithTheFitRule(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage(
            'Cannot credit 100.01 GBP against line line-1: that is more than the 100.00 GBP still creditable on it.',
        );

        LineReliefPolicy::assertFits(self::position(), self::gbp('100.01'), []);
    }

    private static function position(): CreditableLine
    {
        return LineReliefPolicy::position(
            Instant::of(1_700_000_000),
            self::order(),
            self::lines(),
            self::lineId(),
            self::gbp('0'),
            [],
        );
    }

    /** @return array<string, OrderLine> */
    private static function lines(): array
    {
        return [
            'line-1' => new OrderLine(
                self::lineId(),
                None(),
                'Membership',
                1,
                self::gbp('100.00'),
                [],
                [
                    new TaxLine('VAT', 'VAT', TaxTreatment::Exclusive, self::gbp('20.00')),
                    new TaxLine('ZERO', 'Zero rated', TaxTreatment::Exclusive, self::gbp('0.00')),
                ],
                self::gbp('120.00'),
            ),
        ];
    }

    private static function order(): OrderId
    {
        return OrderId::fromString('order-1');
    }

    private static function lineId(): LineId
    {
        return LineId::fromString('line-1');
    }

    private static function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }
}
