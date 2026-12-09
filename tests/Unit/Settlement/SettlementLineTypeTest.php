<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Settlement;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Settlement\SettlementLineType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Vec;

#[CoversClass(SettlementLineType::class)]
final class SettlementLineTypeTest extends TestCase
{
    private function gbp(string $amount): Money
    {
        return Money::of($amount, 'GBP');
    }

    #[Test]
    public function everyKindIsAStableWireValue(): void
    {
        self::assertSame(
            [
                'charge',
                'refund',
                'chargeback',
                'chargeback_reversal',
                'dispute_fee',
                'reserve_hold',
                'reserve_release',
                'merchant_top_up',
                'adjustment',
            ],
            Vec\map(SettlementLineType::cases(), static fn(SettlementLineType $type): string => $type->value),
        );
    }

    /**
     * @return iterable<string, array{SettlementLineType}>
     */
    public static function creditingTypes(): iterable
    {
        yield 'charge' => [SettlementLineType::Charge];
        yield 'chargeback reversal' => [SettlementLineType::ChargebackReversal];
        yield 'reserve release' => [SettlementLineType::ReserveRelease];
        yield 'top up' => [SettlementLineType::MerchantTopUp];
    }

    /**
     * @return iterable<string, array{SettlementLineType}>
     */
    public static function debitingTypes(): iterable
    {
        yield 'refund' => [SettlementLineType::Refund];
        yield 'chargeback' => [SettlementLineType::Chargeback];
        yield 'dispute fee' => [SettlementLineType::DisputeFee];
        yield 'reserve hold' => [SettlementLineType::ReserveHold];
    }

    #[Test]
    #[DataProvider('creditingTypes')]
    public function aCreditingTypePermitsOnlyAPositiveGross(SettlementLineType $type): void
    {
        self::assertTrue($type->permitsGross($this->gbp('10.00')));
        self::assertFalse($type->permitsGross($this->gbp('-10.00')));
        self::assertFalse($type->permitsGross($this->gbp('0.00')));
    }

    #[Test]
    #[DataProvider('debitingTypes')]
    public function aDebitingTypePermitsOnlyANegativeGross(SettlementLineType $type): void
    {
        self::assertTrue($type->permitsGross($this->gbp('-10.00')));
        self::assertFalse($type->permitsGross($this->gbp('10.00')));
        self::assertFalse($type->permitsGross($this->gbp('0.00')));
    }

    #[Test]
    public function anAdjustmentPermitsEitherSignButNeverZero(): void
    {
        // Which way an adjustment runs is exactly what the payout file is telling
        // us; constraining its sign would be inventing a rule the PSP does not have.
        self::assertTrue(SettlementLineType::Adjustment->permitsGross($this->gbp('10.00')));
        self::assertTrue(SettlementLineType::Adjustment->permitsGross($this->gbp('-10.00')));
        self::assertFalse(SettlementLineType::Adjustment->permitsGross($this->gbp('0.00')));
    }
}
