<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Testing\Fakes\Gateway;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayAck;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Ports\Gateway\RefundReason;
use JoelButcher\Billing\Contracts\Ports\Gateway\SupportsRefunds;
use JoelButcher\Billing\Contracts\Shared\ExternalRef;
use Superscript\Monads\Result\Result;

/**
 * A {@see SupportsRefunds} fake that confirms refunds by default and rejects when
 * configured via {@see RecordingGateway::willDecline()}. Each refund instruction
 * is recorded for assertion.
 */
final class FakeRefundGateway extends RecordingGateway implements SupportsRefunds
{
    /** @var list<RecordedRefund> */
    private array $refunds = [];

    /**
     * @return Result<GatewayAck, GatewayError>
     */
    public function refund(ExternalRef $charge, Money $amount, RefundReason $reason): Result
    {
        $this->refunds[] = new RecordedRefund($charge, $amount, $reason);

        return $this->settle('refund');
    }

    /**
     * @return list<RecordedRefund>
     */
    public function refunds(): array
    {
        return $this->refunds;
    }
}
