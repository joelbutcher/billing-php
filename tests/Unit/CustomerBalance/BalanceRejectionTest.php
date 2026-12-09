<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Tests\Unit\CustomerBalance;

use JoelButcher\Billing\Contracts\CustomerBalance\BalanceRejection;
use JoelButcher\Billing\Contracts\CustomerBalance\BalanceRejectionReason;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(BalanceRejection::class)]
#[CoversClass(BalanceRejectionReason::class)]
final class BalanceRejectionTest extends TestCase
{
    #[Test]
    public function insufficientBalanceReasonPinsItsStableWireValue(): void
    {
        self::assertSame('insufficient_balance', BalanceRejectionReason::InsufficientBalance->value);
    }

    #[Test]
    public function insufficientBalanceCarriesItsReasonAndMessage(): void
    {
        $rejection = BalanceRejection::insufficientBalance();

        self::assertSame(BalanceRejectionReason::InsufficientBalance, $rejection->reason);
        self::assertSame('The application would exceed the available balance in that currency.', $rejection->message);
    }

    #[Test]
    public function exceedsRefundableReasonPinsItsStableWireValue(): void
    {
        self::assertSame('exceeds_refundable', BalanceRejectionReason::ExceedsRefundable->value);
    }

    #[Test]
    public function exceedsRefundableCarriesItsReasonAndMessage(): void
    {
        $rejection = BalanceRejection::exceedsRefundable();

        self::assertSame(BalanceRejectionReason::ExceedsRefundable, $rejection->reason);
        self::assertSame(
            'The withdrawal would exceed what can still be refunded on the top-up charge.',
            $rejection->message,
        );
    }

    #[Test]
    public function withdrawalAlreadyFailedReasonPinsItsStableWireValue(): void
    {
        self::assertSame('withdrawal_already_failed', BalanceRejectionReason::WithdrawalAlreadyFailed->value);
    }

    #[Test]
    public function withdrawalAlreadyFailedSaysARetryNeedsANewId(): void
    {
        $rejection = BalanceRejection::withdrawalAlreadyFailed();

        self::assertSame(BalanceRejectionReason::WithdrawalAlreadyFailed, $rejection->reason);
        self::assertSame('This withdrawal already failed; a retry needs a new withdrawal id.', $rejection->message);
    }

    #[Test]
    public function chargeNotATopUpReasonPinsItsStableWireValue(): void
    {
        self::assertSame('charge_not_a_top_up', BalanceRejectionReason::ChargeNotATopUp->value);
    }

    #[Test]
    public function chargeNotATopUpCarriesItsReasonAndMessage(): void
    {
        $rejection = BalanceRejection::chargeNotATopUp();

        self::assertSame(BalanceRejectionReason::ChargeNotATopUp, $rejection->reason);
        self::assertSame(
            'The withdrawal names a charge that did not top up this balance in that currency.',
            $rejection->message,
        );
    }

    #[Test]
    public function exceedsTopUpReasonPinsItsStableWireValue(): void
    {
        self::assertSame('exceeds_top_up', BalanceRejectionReason::ExceedsTopUp->value);
    }

    #[Test]
    public function exceedsTopUpCarriesItsReasonAndMessage(): void
    {
        $rejection = BalanceRejection::exceedsTopUp();

        self::assertSame(BalanceRejectionReason::ExceedsTopUp, $rejection->reason);
        self::assertSame(
            'The withdrawal would exceed what the top-up charge funded on this balance.',
            $rejection->message,
        );
    }

    #[Test]
    public function owedOutstandingReasonPinsItsStableWireValue(): void
    {
        self::assertSame('owed_outstanding', BalanceRejectionReason::OwedOutstanding->value);
    }

    #[Test]
    public function owedOutstandingCarriesItsReasonAndMessage(): void
    {
        $rejection = BalanceRejection::owedOutstanding();

        self::assertSame(BalanceRejectionReason::OwedOutstanding, $rejection->reason);
        self::assertSame(
            'The customer still owes this balance money in that currency; settle it before withdrawing.',
            $rejection->message,
        );
    }
}
