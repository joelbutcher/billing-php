<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Ledger;

use JoelButcher\Billing\Contracts\Ledger\ProvenanceType;
use JoelButcher\Ledger\Contracts\Provenance;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Billing's provenance kinds. The value object itself is the ledger's, and its
 * own suite covers it; what billing owns is the stored value of each kind.
 */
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
    public function aKindIsStoredAsItsValueAndComparedAsItself(): void
    {
        $provenance = new Provenance(ProvenanceType::LenderStatement, 'stmt-1');

        self::assertSame('lender_statement', $provenance->type);
        self::assertTrue($provenance->is(ProvenanceType::LenderStatement));
        self::assertFalse($provenance->is(ProvenanceType::Settlement));
    }
}
