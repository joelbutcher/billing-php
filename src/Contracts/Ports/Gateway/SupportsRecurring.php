<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Ports\Gateway;

use Superscript\Monads\Result\Result;

/**
 * Charging a credential the cardholder agreed to earlier, under the schemes'
 * stored-credential rules.
 *
 * A capability of its own rather than a flavour of {@see SupportsInstantCharge},
 * because sending a compliant stored-credential transaction is a real capability a
 * provider either has or has not: the request must declare who initiated it and chain
 * to the initial transaction, and a provider that cannot carry those fields cannot do
 * this at all — however happily it takes one-off charges.
 *
 * Route `MethodFamily::Recurring` charges through this port, never through
 * {@see SupportsInstantCharge}. Sent as a one-off charge, a merchant-initiated renewal is
 * indistinguishable from a fresh checkout and goes out without the indicator or the
 * network reference the schemes require, so it is declined or accepted with the
 * liability shift stripped.
 *
 * The lifecycle is deliberately the same as an instant charge's, because it genuinely
 * is: what differs is what the transaction must say about itself, not the states it
 * passes through.
 */
interface SupportsRecurring extends PaymentGateway
{
    /**
     * @return Result<GatewayAck, GatewayError>
     */
    public function chargeStoredCredential(RecurringChargeRequest $request): Result;
}
