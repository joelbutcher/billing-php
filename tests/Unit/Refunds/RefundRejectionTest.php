<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\Refunds;

use JoelButcher\Billing\Contracts\Refunds\RefundRejection;
use JoelButcher\Billing\Contracts\Refunds\RefundRejectionReason;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(RefundRejection::class)]
#[CoversClass(RefundRejectionReason::class)]
final class RefundRejectionTest extends TestCase
{
    #[Test]
    public function theRejectionReasonExposesItsStableWireValues(): void
    {
        self::assertSame('exceeds_refundable', RefundRejectionReason::ExceedsRefundable->value);
        self::assertSame('tax_exceeds_relievable', RefundRejectionReason::TaxExceedsRelievable->value);
        self::assertCount(2, RefundRejectionReason::cases());
    }

    #[Test]
    public function exceedsRefundableCarriesItsReasonAndAMessage(): void
    {
        $rejection = RefundRejection::exceedsRefundable();

        self::assertSame(RefundRejectionReason::ExceedsRefundable, $rejection->reason);
        self::assertSame(
            'The refund must be positive and must not take cumulative refunds beyond the captured amount.',
            $rejection->message,
        );
    }

    #[Test]
    public function taxExceedsRelievableCarriesItsReasonAndTheRuleThatFailed(): void
    {
        $rejection = RefundRejection::taxExceedsRelievable('The line bore no tax under LEVY.');

        self::assertSame(RefundRejectionReason::TaxExceedsRelievable, $rejection->reason);
        self::assertSame('The line bore no tax under LEVY.', $rejection->message);
    }
}
