<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Allocation;

use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceKind;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(FundingSourceRef::class)]
#[CoversClass(FundingSourceKind::class)]
final class FundingSourceRefTest extends TestCase
{
    #[Test]
    public function itCarriesItsKindAndReference(): void
    {
        $ref = new FundingSourceRef(FundingSourceKind::CapturedPayment, 'pay-1');

        self::assertSame(FundingSourceKind::CapturedPayment, $ref->kind);
        self::assertSame('pay-1', $ref->reference);
    }

    #[Test]
    public function itRejectsAnEmptyReference(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A funding source reference cannot be empty.');

        new FundingSourceRef(FundingSourceKind::CapturedPayment, '');
    }

    #[Test]
    public function capturedPaymentBuildsACapturedPaymentSource(): void
    {
        $ref = FundingSourceRef::capturedPayment('pay-9');

        self::assertSame(FundingSourceKind::CapturedPayment, $ref->kind);
        self::assertSame('pay-9', $ref->reference);
    }

    #[Test]
    public function balanceApplicationBuildsABalanceApplicationSource(): void
    {
        $ref = FundingSourceRef::balanceApplication('bal-3');

        self::assertSame(FundingSourceKind::BalanceApplication, $ref->kind);
        self::assertSame('bal-3', $ref->reference);
    }

    #[Test]
    public function waiverBuildsAWaiverSource(): void
    {
        $ref = FundingSourceRef::waiver('WVR-1');

        self::assertSame(FundingSourceKind::Waiver, $ref->kind);
        self::assertSame('waiver', $ref->kind->value);
        self::assertSame('WVR-1', $ref->reference);
        self::assertSame('waiver:WVR-1', $ref->key());
    }

    #[Test]
    public function lenderAdvanceBuildsALenderAdvanceSource(): void
    {
        $ref = FundingSourceRef::lenderAdvance('adv-7');

        self::assertSame(FundingSourceKind::LenderAdvance, $ref->kind);
        self::assertSame('adv-7', $ref->reference);
    }

    #[Test]
    public function twoSourcesAreEqualOnlyWhenKindAndReferenceMatch(): void
    {
        $ref = new FundingSourceRef(FundingSourceKind::CapturedPayment, 'pay-1');

        self::assertTrue($ref->equals(new FundingSourceRef(FundingSourceKind::CapturedPayment, 'pay-1')));
        self::assertFalse($ref->equals(new FundingSourceRef(FundingSourceKind::CapturedPayment, 'pay-2')));
        self::assertFalse($ref->equals(new FundingSourceRef(FundingSourceKind::BalanceApplication, 'pay-1')));
    }

    #[Test]
    public function theKindEnumEnumeratesTheThreeValueInSources(): void
    {
        self::assertSame('captured_payment', FundingSourceKind::CapturedPayment->value);
        self::assertSame('balance_application', FundingSourceKind::BalanceApplication->value);
        self::assertSame('lender_advance', FundingSourceKind::LenderAdvance->value);
    }

    #[Test]
    public function itsKeyCombinesKindAndReference(): void
    {
        self::assertSame('captured_payment:pay-1', FundingSourceRef::capturedPayment('pay-1')->key());
        self::assertSame('lender_advance:adv-2', FundingSourceRef::lenderAdvance('adv-2')->key());
    }

    #[Test]
    public function sourcesOfDifferentKindsWithTheSameReferenceHaveDifferentKeys(): void
    {
        self::assertNotSame(
            FundingSourceRef::capturedPayment('x')->key(),
            FundingSourceRef::balanceApplication('x')->key(),
        );
    }
}
