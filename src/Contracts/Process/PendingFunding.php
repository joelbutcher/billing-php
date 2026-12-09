<?php

declare(strict_types=1);

namespace JoelButcher\Billing\Contracts\Process;

use Brick\Money\Money;
use JoelButcher\Billing\Contracts\Allocation\FundingSourceRef;

/**
 * Money a saga has taken ownership of but not yet been able to offer to an obligation:
 * the funding source it came from, and how much of it there is.
 *
 * It exists because dispatch is unordered as well as at-least-once. A capture can be
 * delivered before the `billing.order.placed` that tells a settlement process which order it is
 * for, and a funding fact can arrive before the read side can name the Allocation stream
 * behind that order. Dropping either and waiting for a redelivery is a bet at-least-once
 * does not cover — it promises *one* delivery, not another one after the world has
 * changed — so the fact is recorded as owned the moment it is recognised and offered as
 * soon as a target exists.
 *
 * It is source-shaped rather than payment-shaped: a balance application and a
 * gateway capture are the same thing here — value-in, named by a {@see FundingSourceRef},
 * waiting for a stream to offer it to. One buffer serves both, so neither path can drift
 * into losing money the other keeps.
 *
 * The *identity* that makes a redelivery cost nothing lives elsewhere, in the process's
 * own dedupe records, because the two sources are identified by different things: an
 * envelope event id for a balance application, the gateway's event id paired with its
 * payment for a capture.
 */
final readonly class PendingFunding
{
    public function __construct(
        public FundingSourceRef $source,
        public Money $amount,
    ) {}
}
