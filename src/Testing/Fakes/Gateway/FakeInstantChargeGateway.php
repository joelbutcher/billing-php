<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Testing\Fakes\Gateway;

use JoelButcher\Billing\Contracts\Ports\Gateway\ChargeRequest;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayAck;
use JoelButcher\Billing\Contracts\Ports\Gateway\GatewayError;
use JoelButcher\Billing\Contracts\Ports\Gateway\RecurringChargeRequest;
use JoelButcher\Billing\Contracts\Ports\Gateway\SupportsInstantCharge;
use JoelButcher\Billing\Contracts\Ports\Gateway\SupportsRecurring;
use Psl\Iter;
use RuntimeException;
use Superscript\Monads\Result\Result;

/**
 * A fake that acks one-shot and stored-credential charges by default and declines when
 * configured via {@see RecordingGateway::willDecline()}. Every request is recorded for
 * assertion, and the two kinds are recorded separately: what the scheme needs to see on
 * the wire differs, so a test asserting on a recurring charge must not match a plain one.
 */
final class FakeInstantChargeGateway extends RecordingGateway implements SupportsInstantCharge, SupportsRecurring
{
    /** @var list<ChargeRequest> */
    private array $charges = [];

    /** @var list<RecurringChargeRequest> */
    private array $recurringCharges = [];

    /**
     * @return Result<GatewayAck, GatewayError>
     */
    public function charge(ChargeRequest $request): Result
    {
        $this->charges[] = $request;

        return $this->settle('charge');
    }

    /**
     * @return Result<GatewayAck, GatewayError>
     */
    public function chargeStoredCredential(RecurringChargeRequest $request): Result
    {
        $this->recurringCharges[] = $request;

        return $this->settle('charge');
    }

    /**
     * @return list<RecurringChargeRequest>
     */
    public function recurringCharges(): array
    {
        return $this->recurringCharges;
    }

    /**
     * @return list<ChargeRequest>
     */
    public function charges(): array
    {
        return $this->charges;
    }

    public function lastCharge(): ChargeRequest
    {
        $last = Iter\last($this->charges);

        if ($last === null) {
            throw new RuntimeException('No charge has been received.');
        }

        return $last;
    }
}
