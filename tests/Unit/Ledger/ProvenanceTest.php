<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use InvalidArgumentException;
use JoelButcher\Billing\Contracts\Ledger\Provenance;
use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(Provenance::class)]
#[CoversClass(ProvenanceType::class)]
final class ProvenanceTest extends TestCase
{
    #[Test]
    public function itPinsTheStableValueOfEveryOriginKind(): void
    {
        self::assertSame('payment', ProvenanceType::Payment->value);
        self::assertSame('refund', ProvenanceType::Refund->value);
        self::assertSame('settlement', ProvenanceType::Settlement->value);
        self::assertSame('customer_balance', ProvenanceType::CustomerBalance->value);
        self::assertSame('manual', ProvenanceType::Manual->value);
        self::assertSame('lender_advance', ProvenanceType::LenderAdvance->value);
        self::assertSame('lender_statement', ProvenanceType::LenderStatement->value);
    }

    #[Test]
    public function itExposesItsTypeAndReference(): void
    {
        $provenance = new Provenance(ProvenanceType::Payment, 'pay_123');

        self::assertSame(ProvenanceType::Payment, $provenance->type);
        self::assertSame('pay_123', $provenance->reference);
    }

    #[Test]
    public function itRejectsAnEmptyReference(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new Provenance(ProvenanceType::Payment, '');
    }

    #[Test]
    public function itIsEqualWhenTypeAndReferenceMatch(): void
    {
        self::assertTrue(new Provenance(ProvenanceType::Payment, 'pay_123')->equals(new Provenance(
            ProvenanceType::Payment,
            'pay_123',
        )));
    }

    #[Test]
    public function itDiffersWhenTheTypeDiffers(): void
    {
        self::assertFalse(new Provenance(ProvenanceType::Payment, 'x')->equals(new Provenance(
            ProvenanceType::Refund,
            'x',
        )));
    }

    #[Test]
    public function itDiffersWhenTheReferenceDiffers(): void
    {
        self::assertFalse(new Provenance(ProvenanceType::Payment, 'a')->equals(new Provenance(
            ProvenanceType::Payment,
            'b',
        )));
    }
}
