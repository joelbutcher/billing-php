<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ordering;

use Brick\DateTime\Instant;
use Brick\Money\Money;
use DomainException;
use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ordering\CreditableLine;
use JoelButcher\Billing\Contracts\Ordering\LineId;
use JoelButcher\Billing\Contracts\Ordering\OrderId;
use JoelButcher\Billing\Contracts\Ordering\OrderLine;
use JoelButcher\Billing\Contracts\Ordering\OrderState;
use JoelButcher\Billing\Contracts\Ordering\RelievingDocument;
use JoelButcher\Billing\Contracts\Ordering\TaxLine;
use JoelButcher\Billing\Contracts\Ordering\TaxTotal;
use JoelButcher\Billing\Contracts\Ordering\TaxTreatment;
use JoelButcher\Billing\Contracts\Refunds\RefundId;
use JoelButcher\Billing\Core\Ordering\Event\OrderLineCredited;
use JoelButcher\Billing\Core\Ordering\LineReliefPolicy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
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

        LineReliefPolicy::position(OrderState::Placed, null, self::order(), self::lines(), self::lineId(), []);
    }

    #[Test]
    public function aLineTheOrderDoesNotHaveHasNoPosition(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Cannot credit line line-9: order order-1 has no such line.');

        LineReliefPolicy::position(
            OrderState::Paid,
            Instant::of(1_700_000_000),
            self::order(),
            self::lines(),
            LineId::fromString('line-9'),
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
            OrderState::Paid,
            Instant::of(1_700_000_000),
            self::order(),
            ['line-1' => $credit],
            self::lineId(),
            [],
        );
    }

    #[Test]
    public function thePositionIsTheLineAsChargedLessWhatHasBeenRelieved(): void
    {
        $position = LineReliefPolicy::position(
            OrderState::Paid,
            Instant::of(1_700_000_000),
            self::order(),
            self::lines(),
            self::lineId(),
            [self::relief('note-1', '30.00', '6.00'), self::relief('ref-1', '10.00', '2.00')],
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
    public function thePositionBeforeADocumentLeavesOutEveryReliefItCarries(): void
    {
        $position = LineReliefPolicy::position(
            OrderState::Paid,
            Instant::of(1_700_000_000),
            self::order(),
            self::lines(),
            self::lineId(),
            [
                self::relief('note-1', '30.00', '6.00'),
                self::relief('note-1', '5.00', '1.00', 'credit-2'),
                self::relief('ref-1', '10.00', '2.00'),
            ],
            RelievingDocument::creditNote(OrderId::fromString('note-1'), LineId::fromString('credit-9')),
        );

        self::assertTrue($position->creditedNet->isEqualTo(self::gbp('10.00')));
        self::assertTrue($position->taxes[0]->credited->isEqualTo(self::gbp('2.00')));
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
            OrderState::Paid,
            Instant::of(1_700_000_000),
            self::order(),
            ['line-1' => $line],
            self::lineId(),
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

    #[Test]
    #[DataProvider('endedStates')]
    public function aLineOfAnOrderCalledOffBeforeItWasPaidHasNoPosition(OrderState $state): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage("Cannot credit a line of an order that was {$state->value}.");

        LineReliefPolicy::position(
            $state,
            Instant::of(1_700_000_000),
            self::order(),
            self::lines(),
            self::lineId(),
            [],
        );
    }

    /** @return iterable<string, array{OrderState}> */
    public static function endedStates(): iterable
    {
        yield 'cancelled' => [OrderState::Cancelled];
        yield 'expired' => [OrderState::Expired];
    }

    #[Test]
    public function anIdenticalReliefIsARedelivery(): void
    {
        LineReliefPolicy::assertRedelivery(
            self::recorded(),
            self::gbp('40.00'),
            [
                new TaxTotal('ZERO', self::gbp('0.00')),
                new TaxTotal('VAT', self::gbp('8.00')),
            ],
            self::document(),
        );

        $this->addToAssertionCount(1);
    }

    /**
     * @param list<TaxTotal> $taxes
     */
    #[Test]
    #[DataProvider('differentReliefs')]
    public function aDifferentReliefUnderTheSameIdentityIsRefused(string $net, array $taxes): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(
            'Relief credit_note:note-1:credit-1 was already recorded with different amounts; one identity names two reliefs.',
        );

        LineReliefPolicy::assertRedelivery(self::recorded(), self::gbp($net), $taxes, self::document());
    }

    /** @return iterable<string, array{string, list<TaxTotal>}> */
    public static function differentReliefs(): iterable
    {
        $vat = new TaxTotal('VAT', self::gbp('8.00'));
        $zero = new TaxTotal('ZERO', self::gbp('0.00'));

        yield 'another net' => ['40.01', [$vat, $zero]];
        yield 'another tax amount' => ['40.00', [new TaxTotal('VAT', self::gbp('8.01')), $zero]];
        yield 'a code missing' => ['40.00', [$vat]];
        yield 'another code' => ['40.00', [$vat, new TaxTotal('LEVY', self::gbp('0.00'))]];
        yield 'a code added' => ['40.00', [$vat, $zero, new TaxTotal('LEVY', self::gbp('0.00'))]];
    }

    private static function relief(
        string $document,
        string $net,
        string $vat,
        string $line = 'credit-1',
    ): OrderLineCredited {
        $relievedBy = $document === 'ref-1'
            ? RelievingDocument::refund(RefundId::fromString($document), self::lineId())
            : RelievingDocument::creditNote(OrderId::fromString($document), LineId::fromString($line));

        return new OrderLineCredited(
            self::lineId(),
            self::gbp($net),
            [new TaxTotal('VAT', self::gbp($vat))],
            $relievedBy,
        );
    }

    private static function recorded(): OrderLineCredited
    {
        return new OrderLineCredited(
            self::lineId(),
            self::gbp('40.00'),
            [new TaxTotal('VAT', self::gbp('8.00')), new TaxTotal('ZERO', self::gbp('0.00'))],
            self::document(),
        );
    }

    private static function document(): RelievingDocument
    {
        return RelievingDocument::creditNote(OrderId::fromString('note-1'), LineId::fromString('credit-1'));
    }

    private static function position(): CreditableLine
    {
        return LineReliefPolicy::position(
            OrderState::Paid,
            Instant::of(1_700_000_000),
            self::order(),
            self::lines(),
            self::lineId(),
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
