<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Payments;

use JoelButcher\Billing\Contracts\Payments\DisputeOutcome;
use JoelButcher\Billing\Contracts\Payments\MethodFamily;
use JoelButcher\Billing\Contracts\Payments\PaymentState;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psl\Vec;

#[CoversClass(PaymentState::class)]
#[CoversClass(MethodFamily::class)]
#[CoversClass(DisputeOutcome::class)]
final class PaymentEnumsTest extends TestCase
{
    #[Test]
    public function paymentStatePinsEveryStableWireValue(): void
    {
        self::assertSame(
            [
                'initiated',
                'requires_action',
                'authorized',
                'submitted',
                'confirmed',
                'captured',
                'failed',
                'voided',
                'authorization_expired',
                'disputed',
                'dispute_lost',
            ],
            Vec\map(PaymentState::cases(), static fn(PaymentState $s): string => $s->value),
        );
    }

    #[Test]
    public function disputeOutcomePinsEveryStableWireValue(): void
    {
        self::assertSame(
            ['won', 'lost'],
            Vec\map(DisputeOutcome::cases(), static fn(DisputeOutcome $o): string => $o->value),
        );
    }

    #[Test]
    public function methodFamilyPinsEveryStableWireValue(): void
    {
        self::assertSame(
            [
                'instant',
                'auth_capture',
                'mandate',
                'recurring',
            ],
            Vec\map(MethodFamily::cases(), static fn(MethodFamily $f): string => $f->value),
        );
    }
}
